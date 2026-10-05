<?php

declare(strict_types=1);

/**
 * modules/precios/backend/controller.php
 *
 * Punto de entrada HTTP para el módulo de Actualización de Precios.
 * Todas las acciones están protegidas por verificación de admin token.
 *
 * Parámetro obligatorio: ?action=<nombre_accion>
 *   - preview_unit  → Dry-run de actualización unitaria
 *   - update_unit   → Envío real unitario
 *   - preview_bulk  → Dry-run de carga masiva (archivo)
 *   - update_bulk   → Envío real masivo (archivo)
 */

if (!headers_sent()) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
}

try {
    require_once dirname(__DIR__, 3) . '/config/config.php';
    require_once dirname(__DIR__, 3) . '/src/Database.php';
    require_once dirname(__DIR__, 3) . '/src/SpreadsheetParser.php';
    require_once dirname(__DIR__, 3) . '/src/FalabellaClient.php';
    require_once dirname(__DIR__, 3) . '/src/FalabellaFeedService.php';
    require_once dirname(__DIR__, 3) . '/src/FalabellaUpdateService.php';
    require_once dirname(__DIR__, 3) . '/src/FalabellaController.php';

    // Leer acción del query string
    $action = trim((string) ($_GET['action'] ?? ''));

    if ($action === '') {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'Parámetro ?action requerido.',
            'trace'   => (new Exception('Parámetro ?action requerido.'))->getTraceAsString(),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $controller = new FalabellaController();
    $controller->dispatch($action);
} catch (\Throwable $e) {
    error_log('[FalabellaController] Error no capturado: ' . $e->getMessage());
    $code = $e->getCode();
    $httpCode = (is_int($code) && $code >= 400 && $code < 600) ? $code : 500;
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=UTF-8');
        http_response_code($httpCode);
    }
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
        'trace'   => $e->getTraceAsString(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

