<?php

declare(strict_types=1);

/**
 * FalabellaClient.php — Cliente para la API de Falabella Seller Center.
 *
 * Responsabilidades:
 *  1. Construir la firma HMAC-SHA256 según la especificación de la API.
 *  2. Ejecutar peticiones con cURL con manejo de errores y reintentos.
 *  3. Paginar automáticamente para obtener el catálogo completo.
 *
 * Documentación de referencia:
 *  https://sellercenter.falabella.com/developer/api
 *
 * Firma (según spec):
 *  1. Construir los parámetros de la query: Action, Format, Timestamp,
 *     UserID, Version (y los opcionales como Limit, Offset).
 *  2. Ordenar los parámetros alfabéticamente por clave.
 *  3. Construir el query string URL-encoded.
 *  4. Calcular HMAC-SHA256 del query string con el ApiKey.
 *  5. Añadir Signature al query string (URL-encoded).
 */
class FalabellaClient
{
    /** Read-only publication metadata, using the existing signer and transport. */
    public function getCategoryAttributes(array $account, string $category): array
    {
        return $this->request($this->buildSignedUrl('GetCategoryAttributes', ['PrimaryCategory'=>$category], $account['user_id'], $account['api_key'], '1.0'));
    }

    public function getCategoryTree(array $account): array
    {
        return $this->request($this->buildSignedUrl('GetCategoryTree', [], $account['user_id'], $account['api_key'], '1.0'));
    }

    /** Exact SKU filter; caller must check the response envelope before declaring availability. */
    public function getPublicationProducts(array $account, array $skus, int $offset = 0): array
    {
        return $this->request($this->buildSignedUrl('GetProducts', [
            'SkuSellerList'=>json_encode(array_map('strval', array_values($skus)), JSON_THROW_ON_ERROR),
            'Filter'=>'all', 'Limit'=>100, 'Offset'=>$offset,
        ], $account['user_id'], $account['api_key'], '1.0'));
    }

    /** Publication-only deleted history; renamed SKUs cannot use SkuSellerList. */
    public function getPublicationDeletedProducts(array $account, int $offset = 0): array
    {
        return $this->request($this->buildSignedUrl('GetProducts', [
            'Filter'=>'deleted', 'Limit'=>100, 'Offset'=>$offset,
        ], $account['user_id'], $account['api_key'], '1.0'));
    }

    // Número máximo de reintentos ante errores de red o 5xx
    private const MAX_RETRIES = 3;

    // Pausa entre reintentos en microsegundos (500 ms base)
    private const RETRY_DELAY_US = 500_000;

    // Timeout de conexión en segundos
    private const CONNECT_TIMEOUT = 10;

    // Timeout total por petición en segundos
    private const REQUEST_TIMEOUT = 60;

    /** Consulta de solo lectura: una pagina de 100 ordenes, sin persistencia. */
    public function getOrders(array $account, int $offset = 0): array
    {
        if ($offset < 0) {
            throw new InvalidArgumentException('Offset debe ser no negativo.');
        }
        return $this->request($this->buildSignedUrl(
            'GetOrders',
            ['Limit' => 100, 'Offset' => $offset],
            $account['user_id'],
            $account['api_key'],
            '2.0'
        ));
    }

    /** Consulta de solo lectura de los productos de una orden (API V1). */
    public function getOrderItems(array $account, string $orderId): array
    {
        return $this->request($this->buildSignedUrl(
            'GetOrderItems',
            ['OrderId' => $orderId],
            $account['user_id'],
            $account['api_key'],
            '1.0'
        ));
    }

    private string $apiUrl;
    private string $apiVersion;
    private int    $pageLimit;

    public function __construct(
        string $apiUrl     = FALABELLA_API_URL,
        string $apiVersion = FALABELLA_API_VERSION,
        int    $pageLimit  = FALABELLA_SYNC_LIMIT
    ) {
        $this->apiUrl     = $apiUrl;
        $this->apiVersion = $apiVersion;
        $this->pageLimit  = $pageLimit;
    }

    // ── Firma HMAC-SHA256 ────────────────────────────────────────────────────

    /**
     * Construye la URL firmada para una acción de la API.
     *
     * @param string               $action   Ej: 'GetProducts'
     * @param array<string, mixed> $extra    Parámetros adicionales (Limit, Offset…)
     * @param string               $userId   Email del vendedor
     * @param string               $apiKey   Clave secreta de la cuenta
     * @param string|null          $version Version por llamada; null conserva la configurada.
     *
     * @return string URL completa lista para cURL
     */
    public function buildSignedUrl(
        string $action,
        array  $extra,
        string $userId,
        string $apiKey,
        ?string $version = null
    ): string {
        // Timestamp en formato ISO-8601 UTC
        $timestamp = gmdate('Y-m-d\TH:i:s\Z');

        // Parámetros base (obligatorios según spec)
        $params = array_merge([
            'Action'    => $action,
            'Format'    => 'JSON',
            'Timestamp' => $timestamp,
            'UserID'    => $userId,
            'Version'   => $this->apiVersion,
        ], $extra);

        // Una version explicita prevalece antes de calcular la firma.
        if ($version !== null) {
            $params['Version'] = $version;
        }

        // Ordenar parámetros alfabéticamente por clave (requisito de la API)
        ksort($params);

        // Construir query string con codificación de URL estándar
        $queryString = http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        // Calcular firma HMAC-SHA256
        $signature = hash_hmac('sha256', $queryString, $apiKey);

        // Añadir la firma al query string
        $signedQueryString = $queryString . '&Signature=' . rawurlencode($signature);

        return $this->apiUrl . $signedQueryString;
    }

    // ── Petición HTTP con cURL ───────────────────────────────────────────────

    /**
     * Ejecuta una petición GET con reintentos automáticos.
     *
     * @param string $url URL completa y firmada
     *
     * @return array<string, mixed> Respuesta decodificada del JSON
     * @throws RuntimeException Si falla tras los reintentos máximos
     */
    private function request(string $url): array
    {
        $lastError   = '';
        $lastHttpCode = 0;

        for ($attempt = 1; $attempt <= self::MAX_RETRIES; $attempt++) {
            $ch = curl_init();

            curl_setopt_array($ch, [
                CURLOPT_URL            => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
                CURLOPT_TIMEOUT        => self::REQUEST_TIMEOUT,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HTTPHEADER     => [
                    'Accept: application/json',
                    'User-Agent: FalabellaUnifiedCatalog/1.0',
                ],
            ]);

            $body     = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr  = curl_error($ch);
            curl_close($ch);

            // Error de red o SSL
            if ($body === false || $curlErr !== '') {
                $lastError = "cURL error (intento {$attempt}): {$curlErr}";
                error_log("[FalabellaClient] {$lastError}");
                usleep(self::RETRY_DELAY_US * $attempt);
                continue;
            }

            // Error de servidor (5xx): reintentar
            if ($httpCode >= 500) {
                $lastError = "HTTP {$httpCode} (intento {$attempt})";
                $lastHttpCode = $httpCode;
                error_log("[FalabellaClient] {$lastError}");
                usleep(self::RETRY_DELAY_US * $attempt);
                continue;
            }

            // Error de cliente (4xx): no reintentar
            if ($httpCode >= 400) {
                throw new RuntimeException(
                    "[FalabellaClient] HTTP {$httpCode}: {$body}"
                );
            }

            // Decodificar JSON
            $data = json_decode((string) $body, true);
            if (!is_array($data)) {
                throw new RuntimeException(
                    "[FalabellaClient] Respuesta JSON inválida: " . substr((string) $body, 0, 200)
                );
            }

            return $data;
        }

        throw new RuntimeException(
            "[FalabellaClient] Falló tras " . self::MAX_RETRIES .
            " intentos. Último error: {$lastError} (HTTP {$lastHttpCode})"
        );
    }

    // ── Obtener una página de productos ─────────────────────────────────────

    /**
     * Consulta una página del catálogo de una tienda.
     *
     * @param array<string, string> $account Credenciales: [name, user_id, api_key]
     * @param int                   $offset  Desplazamiento para paginación
     * @param string|null           $updatedAfter Fecha ISO 8601 (ej: 2026-09-17T10:00:00) para sync incremental
     *
     * @return array{
     *   products: array<int, array<string, mixed>>,
     *   total_count: int
     * }
     */
    public function getProducts(array $account, int $offset = 0, ?string $updatedAfter = null): array
    {
        $params = [
            'Limit'  => $this->pageLimit,
            'Offset' => $offset,
        ];

        if ($updatedAfter !== null && $updatedAfter !== '') {
            $params['UpdatedAfter'] = $updatedAfter;
        }

        $url = $this->buildSignedUrl(
            'GetProducts',
            $params,
            $account['user_id'],
            $account['api_key']
        );

        $response = $this->request($url);

        // Navegar la estructura de respuesta de la API de Falabella
        // Estructura esperada: SuccessResponse > Body > Products > Product[]
        $products   = [];
        $totalCount = 0;

        if (isset($response['SuccessResponse']['Body']['Products']['Product'])) {
            $raw = $response['SuccessResponse']['Body']['Products']['Product'];

            // Si solo hay un producto la API puede devolver un objeto, no un array
            if (isset($raw['SellerSku'])) {
                $raw = [$raw];
            }

            $products = $raw;

            // TotalCount es un campo informativo que viene en algunas versiones
            $totalCount = (int) ($response['SuccessResponse']['Body']['Products']['TotalCount']
                ?? count($products));
        }

        return [
            'products'    => $products,
            'total_count' => $totalCount,
        ];
    }

    /**
     * Consulta un producto específico por SellerSku en Falabella Seller Center.
     *
     * @param array<string, string> $account Credenciales: [name, user_id, api_key]
     * @param string                $sku     SellerSku a consultar
     *
     * @return array<string, mixed>|null Datos del producto o null si no se encuentra
     * @throws RuntimeException Si la API responde un error HTTP (4xx/5xx) o de red
     */
    public function getProductBySku(array $account, string $sku): ?array
    {
        $url = $this->buildSignedUrl(
            'GetProducts',
            [
                'Limit'     => 1,
                'Offset'    => 0,
                'SellerSku' => $sku,
            ],
            $account['user_id'],
            $account['api_key']
        );

        $response = $this->request($url);

        $raw = $response['SuccessResponse']['Body']['Products']['Product'] ?? null;
        if ($raw === null) {
            return null;
        }

        if (isset($raw['SellerSku'])) {
            $raw = [$raw];
        }

        if (!is_array($raw) || empty($raw)) {
            return null;
        }

        foreach ($raw as $product) {
            if (
                isset($product['SellerSku']) &&
                strtolower(trim((string) $product['SellerSku'])) === strtolower(trim($sku))
            ) {
                return $product;
            }
        }

        return $raw[0] ?? null;
    }

    // ── Paginación completa ──────────────────────────────────────────────────

    /**
     * Descarga el catálogo completo de una tienda iterando con paginación.
     *
     * @param array<string, string> $account
     * @param callable|null         $onPageFetched Callback(int $offset, int $fetched) para progreso
     *
     * @return array<int, array<string, mixed>> Lista plana de todos los productos
     */
    public function fetchAllProducts(array $account, ?callable $onPageFetched = null): array
    {
        $allProducts = [];
        $offset      = 0;

        do {
            $page = $this->getProducts($account, $offset);

            if (empty($page['products'])) {
                break;
            }

            $allProducts = array_merge($allProducts, $page['products']);
            $fetched     = count($page['products']);

            if ($onPageFetched !== null) {
                $onPageFetched($offset, $fetched);
            }

            $offset += $this->pageLimit;

            // Condición de salida: si la página trajo menos que el límite,
            // no hay más páginas disponibles.
        } while ($fetched >= $this->pageLimit);

        return $allProducts;
    }

    /**
     * Extrae el SKU Padre Base mediante cruce inteligente del SKU con el Título
     * (eliminando tallas, colores o marcas de borrado).
     *
     * Ejemplos:
     *  - AC-103-FUC-10-12 (Pantaleta Cotton Spandex AC-103) => AC-103
     *  - RIP-101-1-XS (Delantal 101-1)                     => 101-1
     *  - 10-NEG-34 (Alpargata 10-NEG Lona Negra)           => 10-NEG
     *  - 100-AZUETN-34 (Alpargata 100-AZUETN)              => 100-AZUETN
     *  - AS-203-AZU-10-12 (Top niña AS-203)                => AS-203
     *  - YM-97-GRI-UNICA (Bata hombre YM-97)               => YM-97
     */
    public static function extractBaseParentSku(string $sku, string $title = ''): string
    {
        $sku = trim($sku);
        if ($sku === '') {
            return '';
        }

        // 1. Quitar marca de borrado si existe (_DELETED_...)
        if (stripos($sku, '_DELETED_') !== false) {
            $parts = explode('_DELETED_', $sku);
            $sku = trim($parts[0]);
        }

        // 2. Prefijo L- (Lady Genny canal alternativo / producto aparte)
        //    Ejemplos: L-C-981-BUR-S => L-C-981, L-BB-169-MEN-18-24M => L-BB-169, L-A-107-BLA => L-A-107
        if (preg_match('/^(L-[A-Z]{1,3}-\d+[A-Z]?)(?:-|$)/i', $sku, $m)) {
            return strtoupper($m[1]);
        }

        // 3. Delantales y Uniformes RIP (Ripley)
        //    Con subdiseño: RIP-101-1-XS => RIP-101-1, RIP-200-1-M => RIP-200-1
        if (preg_match('/^(RIP-\d+-\d+)(?:-|$)/i', $sku, $m)) {
            return strtoupper($m[1]);
        }
        //    Directo: RIP-602-S => RIP-602, RIP-805-38 => RIP-805, RIP-1877-L => RIP-1877
        if (preg_match('/^(RIP-\d+)(?:-|$)/i', $sku, $m)) {
            return strtoupper($m[1]);
        }

        // 4. Alpargatas y Calzado (inician con número de modelo):
        //    Ejemplos: 110-JAC-34 => 110-JAC, 70-ANIPRI-35 => 70-ANIPRI, 100-AZUETN-37 => 100-AZUETN,
        //              25-1-NEGGOM-35 => 25-1-NEGGOM, 65-CAF-38 => 65-CAF, 10-NEG-34 => 10-NEG, 80-1-TER-38 => 80-1-TER
        if (preg_match('/^(\d+(?:-\d+)?-[A-Z]+)(?:-\d{2})?$/i', $sku, $m)) {
            return strtoupper($m[1]);
        }

        // 5. Modelos estándar de vestuario / lencería:
        //    Ejemplos: C-333-AZU-L => C-333, C-325-BUR-L => C-325, C-359-NEG-M => C-359,
        //              AM-376-BLA-M => AM-376, S-329C-NEG-34C => S-329C, YM-97-GRI-UNICA => YM-97
        if (preg_match('/^([A-Z]{1,3}-\d+[A-Z]?)(?:-|$)/i', $sku, $m)) {
            return strtoupper($m[1]);
        }

        // 6. Si viene el título y no coincidieron las reglas anteriores, probar tokens en título
        //    REGLA ESTRICTA: Candidatos de longitud mínima 3 y flag UTF-8 /u para evitar 'C' o 'A' sueltas
        if ($title !== '') {
            $cleanTitle = preg_replace('/[^\p{L}\p{N}\-]/u', ' ', $title);
            $tokens = explode('-', $sku);
            for ($len = count($tokens) - 1; $len >= 1; $len--) {
                $candidate = implode('-', array_slice($tokens, 0, $len));
                if (mb_strlen($candidate, 'UTF-8') >= 3 && preg_match('/(?:\b|^)' . preg_quote($candidate, '/') . '(?:\b|$)/iu', $cleanTitle)) {
                    return strtoupper($candidate);
                }
            }
        }

        // 7. Fallback por tokens: Descarte tradicional de talla y color
        $tokens = explode('-', $sku);
        if (count($tokens) > 1) {
            $lastToken = end($tokens);
            $lastTokenUpper = strtoupper(trim($lastToken));

            // Rango numérico o de tallas e.g. 10-12, 35-36, S-M
            if (count($tokens) >= 3) {
                $prevToken = $tokens[count($tokens) - 2];
                $pair = strtoupper($prevToken . '-' . $lastToken);
                if (preg_match('/^(\d{1,2}-\d{1,2}|[A-Z]{1,2}-[A-Z]{1,2})$/', $pair)) {
                    array_pop($tokens);
                    array_pop($tokens);
                    $res = implode('-', $tokens);
                    return mb_strlen($res) >= 3 ? strtoupper($res) : $sku;
                }
            }

            $textSizes = ['XXS', 'XS', 'S', 'M', 'L', 'XL', 'XXL', '2XL', '3XL', '4XL', 'UNICA', 'U'];
            $isSize = in_array($lastTokenUpper, $textSizes, true)
                   || preg_match('/^(\d{1,2}[A-Z]?|\d+(?:L|ML|C|M|KG|G))$/i', $lastTokenUpper);

            if ($isSize) {
                array_pop($tokens);
                // Si el anterior es un color de 3 letras (BLA, NEG, etc.) y quedan al menos 2 tokens
                if (count($tokens) >= 2) {
                    $prev = strtoupper(end($tokens));
                    if (strlen($prev) >= 3 && strlen($prev) <= 4 && ctype_alpha($prev)) {
                        array_pop($tokens);
                    }
                }
                $res = implode('-', $tokens);
                return mb_strlen($res) >= 3 ? strtoupper($res) : $sku;
            }
        }

        return $sku;
    }

    // ── Normalizar producto crudo de la API ──────────────────────────────────

    /**
     * Extrae los campos relevantes de la respuesta cruda de la API.
     *
     * La estructura de la API de Falabella puede variar; este método
     * aplica valores por defecto seguros para cada campo.
     *
     * @param array<string, mixed> $raw Producto crudo de la API
     *
     * @return array<string, mixed> Producto normalizado
     */
    public function normalizeProduct(array $raw): array
    {
        // ── Imagen ────────────────────────────────────────────────────────────
        $imageUrl = $raw['MainImage'] ?? null;
        if (!$imageUrl && !empty($raw['Images']['Image'])) {
            $img = $raw['Images']['Image'];
            $imageUrl = is_array($img) ? ($img[0] ?? null) : $img;
        }

        // ── Precio y stock desde BusinessUnits ────────────────────────────────
        $bu = $raw['BusinessUnits']['BusinessUnit'] ?? null;
        if (!empty($bu) && isset($bu[0])) {
            $bu = $bu[0];
        }

        $toDecimal = static fn(mixed $v): ?float =>
            ($v !== null && $v !== '') ? round((float) $v, 2) : null;

        $regularPrice = $toDecimal($bu['Price']        ?? null);
        $salePrice    = $toDecimal($bu['SpecialPrice']  ?? null);
        $stock        = (int) ($bu['Stock'] ?? 0);

        // ── SKUs ──────────────────────────────────────────────────────────────
        $sellerSku = trim((string) ($raw['SellerSku'] ?? ''));
        $parentSku = trim((string) ($raw['ParentSku'] ?? $sellerSku));

        // ── Título ────────────────────────────────────────────────────────────
        $title = trim((string) ($raw['Name'] ?? $raw['Title'] ?? 'Sin título'));

        // ── Estado y detección de borrados ────────────────────────────────────
        $isDeleted = (stripos($sellerSku, '_DELETED_') !== false) || (stripos($parentSku, '_DELETED_') !== false);

        $rawStatus  = strtolower(trim((string) ($bu['Status'] ?? $raw['Status'] ?? 'active')));
        $validStatuses = ['active', 'inactive', 'deleted', 'image_missing', 'pending'];
        $status = in_array($rawStatus, $validStatuses, true) ? $rawStatus : 'inactive';

        if ($isDeleted) {
            $status = 'deleted';
        }

        // ── Extracción inteligente de SKU Padre Base ──────────────────────────
        $baseParentSku = self::extractBaseParentSku($sellerSku ?: $parentSku, $title);
        if ($baseParentSku === '' && $parentSku !== '') {
            $baseParentSku = self::extractBaseParentSku($parentSku, $title);
        }
        $model = trim((string) ($raw['Model'] ?? ''));
        if ($model === '') {
            $model = $baseParentSku;
        }

        // Talla y Color que vienen en la API
        $talla = trim((string) ($raw['Talla'] ?? ''));
        $color = trim((string) ($raw['Color'] ?? $raw['ColorBasico'] ?? ''));

        // Enlace directo al producto y ShopSku devuelto por la API de Falabella
        $shopSku      = trim((string) ($raw['ShopSku'] ?? ''));
        $falabellaUrl = trim((string) ($raw['Url']     ?? ''));

        // ContentScore y QCStatus devueltos por Falabella
        $contentScore = (isset($raw['ContentScore']) && is_numeric($raw['ContentScore']))
            ? (int) $raw['ContentScore']
            : null;

        $qcStatusRaw = trim((string) ($raw['QCStatus'] ?? ''));
        $qcStatus    = $qcStatusRaw !== '' ? strtolower($qcStatusRaw) : null;

        return [
            'seller_sku'      => $sellerSku,
            'shop_sku'        => $shopSku,
            'falabella_url'   => $falabellaUrl,
            'parent_sku'      => $parentSku ?: $sellerSku,
            'base_parent_sku' => $baseParentSku,
            'model'           => $model,
            'title'           => $title,
            'brand'           => trim((string) ($raw['Brand']           ?? '')),
            'category'        => trim((string) ($raw['PrimaryCategory'] ?? '')),
            'talla'           => $talla,
            'color'           => $color,
            'content_score'   => $contentScore,
            'qc_status'       => $qcStatus,
            'image_url'       => $imageUrl,
            'stock'           => $stock,
            'regular_price'   => $regularPrice,
            'sale_price'      => $salePrice,
            'status'          => $status,
            'is_deleted'      => $isDeleted,
        ];
    }
}
