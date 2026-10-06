<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/FalabellaFeedService.php';
require_once __DIR__ . '/FalabellaUpdateService.php';

/**
 * FalabellaController.php — Módulo de Actualización de Precios
 *
 * Controlador central para todos los endpoints del módulo de precios.
 * Implementa:
 *  1. Verificación de permisos (is_admin / owner) en TODOS los endpoints.
 *  2. Enrutamiento de acciones hacia FalabellaUpdateService y FalabellaFeedService.
 *  3. Respuestas JSON estandarizadas.
 *
 * Endpoints manejados:
 *  POST /modules/precios/backend/controller.php?action=preview_unit    — Dry-run unitario
 *  POST /modules/precios/backend/controller.php?action=update_unit     — Envío real unitario
 *  POST /modules/precios/backend/controller.php?action=preview_bulk    — Dry-run masivo
 *  POST /modules/precios/backend/controller.php?action=update_bulk     — Envío real masivo
 */
class FalabellaController
{
    private FalabellaUpdateService $updateService;
    private FalabellaFeedService   $feedService;

    public function __construct()
    {
        $this->updateService = new FalabellaUpdateService();
        $this->feedService   = new FalabellaFeedService();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // AUTENTICACIÓN / AUTORIZACIÓN
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Verifica que el token de la petición corresponda a un usuario administrador.
     *
     * En esta arquitectura la autenticación se gestiona mediante un header
     * X-Admin-Token o, en su defecto, con el campo admin_token del POST/GET.
     * El token se compara contra ADMIN_TOKEN definido en .env.
     *
     * @throws RuntimeException con código HTTP 403 si no autorizado
     */
    private function requireAdmin(): void
    {
        // Leer token desde header HTTP o parámetro de request
        $token = $_SERVER['HTTP_X_ADMIN_TOKEN']
            ?? $_POST['admin_token']
            ?? $_GET['admin_token']
            ?? '';

        $expectedToken = env('ADMIN_TOKEN', '');

        if ($expectedToken === '') {
            // Sin token configurado: modo desarrollo, permitir
            // NOTA: En producción ADMIN_TOKEN debe estar definido en .env
            error_log('[FalabellaController] ADVERTENCIA: ADMIN_TOKEN no configurado en .env');
            return;
        }

        if (!hash_equals($expectedToken, (string) $token)) {
            throw new RuntimeException('Acceso denegado. Se requieren permisos de administrador.', 403);
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // DESPACHADOR DE ACCIONES
    // ─────────────────────────────────────────────────────────────────────────

    public function dispatch(string $action): void
    {
        try {
            // Protección de autorización en TODOS los endpoints
            $this->requireAdmin();

            match ($action) {
                'preview_unit' => $this->actionPreviewUnit(),
                'update_unit'  => $this->actionUpdateUnit(),
                'preview_bulk' => $this->actionPreviewBulk(),
                'update_bulk'  => $this->actionUpdateBulk(),
                default        => $this->notFound($action),
            };
        } catch (\Throwable $e) {
            $code = $e->getCode();
            $httpCode = (is_int($code) && $code >= 400 && $code < 600) ? $code : 500;
            $this->jsonError($e->getMessage(), $httpCode, $e->getTraceAsString());
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // ACCIONES — UNITARIAS
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Dry-run de actualización unitaria.
     * Expande SKU padre, aplica reglas y retorna resumen sin enviar a la API.
     */
    private function actionPreviewUnit(): void
    {
        $this->requirePost();

        try {
            $item = $this->parseUnitPayload();

            // Aplicar anti-fraude vía servicio (reutilizamos parsePriceFile con array virtual)
            $parseResult = $this->updateService->parsePriceFile(
                $this->buildTempCsvFromUnit($item),
                'unit_update.csv'
            );

            if (empty($parseResult['valid'])) {
                $this->jsonError(
                    'SKU rechazado por el Escudo Anti-Fraude: ' .
                    ($parseResult['rejected'][0]['reason'] ?? 'Datos inválidos.'),
                    400
                );
                return;
            }

            // Expandir SKU padre si corresponde
            $expanded = $this->updateService->expandParentSkus($parseResult['valid']);

            $this->jsonSuccess([
                'dry_run'    => true,
                'items'      => $expanded,
                'summary'    => $parseResult['summary'],
                'rejected'   => $parseResult['rejected'],
                'sku_count'  => count($expanded),
            ]);

        } catch (\Throwable $e) {
            $this->jsonError($e->getMessage(), 400, $e->getTraceAsString());
        }
    }

    /**
     * Envío real unitario: genera XML y despacha a Falabella.
     */
    private function actionUpdateUnit(): void
    {
        $this->requirePost();

        try {
            $item = $this->parseUnitPayload();

            $parseResult = $this->updateService->parsePriceFile(
                $this->buildTempCsvFromUnit($item),
                'unit_update.csv'
            );

            if (empty($parseResult['valid'])) {
                $this->jsonError(
                    'SKU rechazado por el Escudo Anti-Fraude: ' .
                    ($parseResult['rejected'][0]['reason'] ?? 'Datos inválidos.'),
                    400
                );
                return;
            }

            $expanded = $this->updateService->expandParentSkus($parseResult['valid']);

            // Generar XML de precio
            $xml = $this->feedService->buildPriceFeedXml($expanded);

            // Despachar a todas las cuentas configuradas
            $results = [];
            foreach (FALABELLA_ACCOUNTS as $account) {
                $dispatchResult = $this->feedService->dispatchFeed(
                    $account,
                    $xml,
                    'price_update'
                );
                $results[] = [
                    'store'    => $account['name'],
                    'success'  => $dispatchResult['success'],
                    'feed_id'  => $dispatchResult['feed_id'] ?? null,
                    'error'    => $dispatchResult['error'] ?? null,
                ];
            }

            // Actualizar BD local
            $this->updateService->updateLocalPrices($expanded, false);

            $this->jsonSuccess([
                'dry_run'   => false,
                'sku_count' => count($expanded),
                'stores'    => $results,
                'rejected'  => $parseResult['rejected'],
            ]);

        } catch (\Throwable $e) {
            $this->jsonError($e->getMessage(), 500, $e->getTraceAsString());
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // ACCIONES — MASIVAS
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Dry-run de carga masiva desde planilla.
     * Lee y valida el archivo, retorna resumen para modal de confirmación.
     */
    private function actionPreviewBulk(): void
    {
        $this->requirePost();

        try {
            $uploadedFile = $this->requireFileUpload('file');

            $parseResult = $this->updateService->parsePriceFile(
                $uploadedFile['tmp_name'],
                $uploadedFile['name']
            );

            // Expandir SKUs Padre en el preview
            if (!empty($parseResult['valid'])) {
                $expanded = $this->updateService->expandParentSkus($parseResult['valid']);
            } else {
                $expanded = [];
            }

            $this->jsonSuccess([
                'dry_run'   => true,
                'summary'   => array_merge($parseResult['summary'], [
                    'total_valid' => count($expanded),
                ]),
                'items'     => $expanded,
                'rejected'  => $parseResult['rejected'],
                'sku_count' => count($expanded),
            ]);

        } catch (\Throwable $e) {
            $this->jsonError($e->getMessage(), 400, $e->getTraceAsString());
        }
    }

    /**
     * Envío real masivo: procesa planilla y despacha feed a Falabella.
     */
    private function actionUpdateBulk(): void
    {
        $this->requirePost();
        set_time_limit(0);
        ini_set('memory_limit', '512M');

        try {
            $uploadedFile = $this->requireFileUpload('file');

            $parseResult = $this->updateService->parsePriceFile(
                $uploadedFile['tmp_name'],
                $uploadedFile['name']
            );

            if (empty($parseResult['valid'])) {
                $this->jsonError(
                    'No se encontraron ítems válidos en la planilla. ' .
                    count($parseResult['rejected']) . ' filas rechazadas.',
                    400
                );
                return;
            }

            $expanded = $this->updateService->expandParentSkus($parseResult['valid']);

            // Generar XML
            $xml = $this->feedService->buildPriceFeedXml($expanded);

            // Despachar a cada tienda
            $results = [];
            foreach (FALABELLA_ACCOUNTS as $account) {
                $dispatchResult = $this->feedService->dispatchFeed(
                    $account,
                    $xml,
                    'price_update_bulk'
                );
                $results[] = [
                    'store'   => $account['name'],
                    'success' => $dispatchResult['success'],
                    'feed_id' => $dispatchResult['feed_id'] ?? null,
                    'error'   => $dispatchResult['error'] ?? null,
                ];
            }

            // Actualizar BD local
            $localResult = $this->updateService->updateLocalPrices($expanded, false);

            $this->jsonSuccess([
                'dry_run'     => false,
                'sku_count'   => count($expanded),
                'stores'      => $results,
                'local_db'    => $localResult,
                'rejected'    => $parseResult['rejected'],
                'summary'     => $parseResult['summary'],
            ]);

        } catch (\Throwable $e) {
            $this->jsonError($e->getMessage(), 500, $e->getTraceAsString());
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // HELPERS
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Lee y valida el payload de actualización unitaria desde $_POST.
     */
    private function parseUnitPayload(): array
    {
        $sku          = trim((string) ($_POST['sku'] ?? ''));
        $priceRaw     = trim((string) ($_POST['price'] ?? ''));
        $salePriceRaw = trim((string) ($_POST['sale_price'] ?? ''));
        $dateFrom     = trim((string) ($_POST['date_from'] ?? ''));
        $dateTo       = trim((string) ($_POST['date_to'] ?? ''));

        if ($sku === '') {
            throw new InvalidArgumentException('El campo SKU es obligatorio.');
        }
        if ($priceRaw === '') {
            throw new InvalidArgumentException('El Precio Normal es obligatorio.');
        }

        return [
            'sku'        => $sku,
            'price_raw'  => $priceRaw,
            'sale_raw'   => $salePriceRaw,
            'date_from'  => $dateFrom,
            'date_to'    => $dateTo,
        ];
    }

    /**
     * Genera un archivo CSV temporal en memoria para reutilizar el parser.
     */
    private function buildTempCsvFromUnit(array $item): string
    {
        $tmpPath = sys_get_temp_dir() . '/falabella_unit_' . uniqid() . '.csv';

        $lines = [
            "SKU,Precio Normal,Precio Oferta,Fecha Inicio Oferta,Fecha Fin Oferta",
            implode(',', [
                $item['sku'],
                $item['price_raw'],
                $item['sale_raw'],
                $item['date_from'],
                $item['date_to'],
            ]),
        ];

        file_put_contents($tmpPath, implode("\n", $lines));

        // Registrar cleanup al terminar la petición
        register_shutdown_function(static function () use ($tmpPath) {
            if (file_exists($tmpPath)) {
                unlink($tmpPath);
            }
        });

        return $tmpPath;
    }

    /** Verifica que la petición sea POST */
    private function requirePost(): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            throw new RuntimeException('Método no permitido. Usar POST.', 405);
        }
    }

    /** Valida y retorna datos de un archivo subido */
    private function requireFileUpload(string $field): array
    {
        if (!isset($_FILES[$field]) || $_FILES[$field]['error'] !== UPLOAD_ERR_OK) {
            $code = $_FILES[$field]['error'] ?? 'desconocido';
            throw new InvalidArgumentException("Error al subir archivo (Código: {$code}).");
        }
        if ((int) $_FILES[$field]['size'] === 0) {
            throw new InvalidArgumentException('El archivo subido está vacío.');
        }
        return $_FILES[$field];
    }

    /** Respuesta JSON de éxito */
    private function jsonSuccess(array $data): void
    {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=UTF-8');
        }
        echo json_encode(
            array_merge(['success' => true], $data),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    /** Respuesta JSON de error */
    private function jsonError(string $message, int $httpCode = 500, ?string $trace = null): void
    {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=UTF-8');
            http_response_code($httpCode);
        }
        $response = [
            'success' => false,
            'message' => $message,
        ];
        if ($trace !== null) {
            $response['trace'] = $trace;
        }
        echo json_encode(
            $response,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    /** Acción no encontrada */
    private function notFound(string $action): void
    {
        throw new RuntimeException("Acción desconocida: '{$action}'", 404);
    }
}

