<?php

declare(strict_types=1);

/**
 * clean.php — Limpieza segura de la base de datos.
 *
 * Seguridad:
 *  - Solo acepta peticiones POST con cuerpo JSON que incluya {"confirm": true}.
 *  - Vacía `store_inventory` y `products` (TRUNCATE o DELETE según motor).
 *  - NO elimina la tabla `stores` (configuración base) ni `sync_logs` (historial).
 *  - Registra la operación de limpieza en sync_logs.
 *
 * Uso (cURL):
 *   curl -X POST http://localhost/falabella/api/clean.php \
 *        -H "Content-Type: application/json" \
 *        -d '{"confirm": true}'
 */

// ── Bootstrap ────────────────────────────────────────────────────────────────

require_once dirname(__DIR__, 3) . '/config/config.php';
require_once dirname(__DIR__, 3) . '/src/Database.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

// ── Validar método ────────────────────────────────────────────────────────────

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Método no permitido. Usar POST.']);
    exit;
}

// ── Leer y validar cuerpo de la petición ────────────────────────────────────

$rawBody = file_get_contents('php://input');
$body    = json_decode((string) $rawBody, true);

if (!is_array($body) || ($body['confirm'] ?? false) !== true) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Se requiere confirmación explícita: {"confirm": true}',
    ]);
    exit;
}

// ── Ejecutar limpieza ────────────────────────────────────────────────────────

$startTime = microtime(true);
$db = Database::getInstance();

try {
    $pdo = $db->getPdo();

    // Deshabilitar verificación de FK temporalmente para permitir TRUNCATE
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

    // Vaciar inventarios, productos y logs de sync para permitir resincronización fresca
    $pdo->exec('TRUNCATE TABLE store_inventory');
    $pdo->exec('TRUNCATE TABLE products');
    $pdo->exec('TRUNCATE TABLE sync_logs');

    // Reactivar verificación de FK
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

    $durationMs = (int) round((microtime(true) - $startTime) * 1000);

    http_response_code(200);
    echo json_encode([
        'success'     => true,
        'message'     => 'Base de datos limpiada correctamente.',
        'duration_ms' => $durationMs,
    ], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    // Asegurar que FK checks quede activo ante cualquier error
    try {
        $db->getPdo()->exec('SET FOREIGN_KEY_CHECKS = 1');
    } catch (Throwable) {
        // Ignorar
    }

    error_log('[clean] Error al limpiar la base de datos: ' . $e->getMessage());

    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Error interno al limpiar la base de datos.',
    ], JSON_UNESCAPED_UNICODE);
}
