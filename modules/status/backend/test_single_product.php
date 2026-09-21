<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/config/config.php';
require_once dirname(__DIR__, 3) . '/src/Database.php';
require_once dirname(__DIR__, 3) . '/src/FalabellaFeedService.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

$raw = file_get_contents('php://input');
$input = [];
if ($raw) {
    $input = json_decode($raw, true) ?: [];
}
$input = array_merge($_REQUEST, $input);

$action = strtolower(trim((string) ($input['action'] ?? 'inspect')));
$sku    = trim((string) ($input['sku'] ?? ''));
$storeName = trim((string) ($input['store'] ?? 'CrazyFamily'));

try {
    $db = Database::getInstance();
    $feedService = new FalabellaFeedService();

    // ── Acción: Consultar Estado de un Feed ID existente ─────────────────────
    if ($action === 'check_feed') {
        $feedId = trim((string) ($input['feed_id'] ?? ''));
        if ($feedId === '') {
            throw new InvalidArgumentException("Se requiere 'feed_id' para consultar el estado.");
        }

        // Buscar cuenta
        $account = null;
        foreach (FALABELLA_ACCOUNTS as $acc) {
            if ($acc['name'] === $storeName) {
                $account = $acc;
                break;
            }
        }
        if (!$account) {
            $account = FALABELLA_ACCOUNTS[0];
        }

        $res = $feedService->getFeedStatus($account, $feedId);
        echo json_encode([
            'success' => true,
            'feed_id' => $feedId,
            'store'   => $account['name'],
            'status'  => $res,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($sku === '') {
        throw new InvalidArgumentException("Por favor ingresa un SKU de vendedor para probar.");
    }

    // Buscar el producto en la BD local
    $sql = <<<SQL
        SELECT 
            si.id AS inventory_id,
            si.store_id,
            st.name AS store_name,
            si.seller_sku,
            si.shop_sku,
            si.falabella_url,
            si.stock,
            si.regular_price,
            si.sale_price,
            si.status,
            si.last_synced_at,
            p.id AS product_id,
            p.parent_sku,
            p.model,
            p.title,
            p.brand,
            p.image_url
        FROM store_inventory si
        JOIN stores st ON si.store_id = st.id
        JOIN products p ON si.product_id = p.id
        WHERE UPPER(si.seller_sku) = UPPER(:sku)
SQL;

    $localRows = $db->fetchAll($sql, [':sku' => $sku]);

    // ── Acción 1: Inspeccionar Datos Locales ──────────────────────────────────
    if ($action === 'inspect') {
        echo json_encode([
            'success'      => true,
            'sku'          => $sku,
            'found_in_db'  => !empty($localRows),
            'stores_count' => count($localRows),
            'stores_data'  => $localRows,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Identificar cuenta para prueba
    $account = null;
    foreach (FALABELLA_ACCOUNTS as $acc) {
        if ($acc['name'] === $storeName) {
            $account = $acc;
            break;
        }
    }
    if (!$account) {
        throw new InvalidArgumentException("Tienda '{$storeName}' no encontrada en la configuración.");
    }

    // ── Acción 2: Actualizar Stock de 1 Producto y Enviar Feed ───────────────
    if ($action === 'set_stock') {
        if (!isset($input['quantity'])) {
            throw new InvalidArgumentException("Debes especificar la 'quantity' (stock deseado).");
        }
        $newStock = max(0, (int) $input['quantity']);

        // Actualizar en BD local si existe
        $db->query(
            'UPDATE store_inventory si
             JOIN stores st ON si.store_id = st.id
             SET si.stock = :stock, si.last_synced_at = NOW()
             WHERE UPPER(si.seller_sku) = UPPER(:sku) AND st.name = :store_name',
            [
                ':stock'      => $newStock,
                ':sku'        => $sku,
                ':store_name' => $storeName,
            ]
        );

        // Generar XML
        $xml = $feedService->buildStockFeedXml([
            ['seller_sku' => $sku, 'quantity' => $newStock],
        ]);

        // Despachar a Falabella
        $feedRes = $feedService->dispatchFeed($account, $xml, 'single_test_stock');

        echo json_encode([
            'success'       => $feedRes['success'],
            'action'        => 'set_stock',
            'sku'           => $sku,
            'store'         => $storeName,
            'new_stock'     => $newStock,
            'feed_id'       => $feedRes['feed_id'],
            'error'         => $feedRes['error'],
            'sent_xml'      => $xml,
            'raw_response'  => $feedRes['raw_response'],
            'http_code'     => $feedRes['http_code'],
            'message'       => $feedRes['success']
                ? "Stock de {$sku} actualizado a {$newStock} en {$storeName} y feed despachado exitosamente (Feed ID: {$feedRes['feed_id']})."
                : "Error al enviar el feed de stock: {$feedRes['error']}",
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ── Acción 3: Cambiar Estado (Active/Inactive) de 1 Producto ──────────────
    if ($action === 'set_status') {
        $targetStatus = strtolower(trim((string) ($input['status'] ?? 'active')));
        $targetStatus = $targetStatus === 'active' ? 'active' : 'inactive';

        // Actualizar en BD local
        $db->query(
            'UPDATE store_inventory si
             JOIN stores st ON si.store_id = st.id
             SET si.status = :status, si.last_synced_at = NOW()
             WHERE UPPER(si.seller_sku) = UPPER(:sku) AND st.name = :store_name',
            [
                ':status'     => $targetStatus,
                ':sku'        => $sku,
                ':store_name' => $storeName,
            ]
        );

        // Generar XML
        $xml = $feedService->buildStatusFeedXml([$sku], $targetStatus, false);

        // Despachar a Falabella
        $feedRes = $feedService->dispatchFeed($account, $xml, 'single_test_status');

        echo json_encode([
            'success'       => $feedRes['success'],
            'action'        => 'set_status',
            'sku'           => $sku,
            'store'         => $storeName,
            'new_status'    => $targetStatus,
            'feed_id'       => $feedRes['feed_id'],
            'error'         => $feedRes['error'],
            'sent_xml'      => $xml,
            'raw_response'  => $feedRes['raw_response'],
            'http_code'     => $feedRes['http_code'],
            'message'       => $feedRes['success']
                ? "Estado de {$sku} cambiado a {$targetStatus} en {$storeName} y feed despachado exitosamente (Feed ID: {$feedRes['feed_id']})."
                : "Error al enviar el feed de estado: {$feedRes['error']}",
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;
    }

    throw new InvalidArgumentException("Acción desconocida: '{$action}'");

} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error'   => $e->getMessage(),
        'file'    => basename($e->getFile()),
        'line'    => $e->getLine(),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
}
