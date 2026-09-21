<?php

declare(strict_types=1);

/**
 * api/reindex_parents.php — Reindexación y normalización masiva de SKUs Padres.
 *
 * Corrige la asociación de variantes a sus respectivos productos padres:
 * - Separa variantes agrupadas erróneamente (ej. C-333, C-325, C-359).
 * - Mantiene productos L- como publicaciones independientes (ej. L-C-981).
 * - Asigna padres correctos a RIP y Alpargatas.
 * - Limpia productos padres corruptos de 1 o 2 letras (C, A, AM).
 *
 * Puede ejecutarse desde el navegador (GET) o desde línea de comandos (CLI).
 */

set_time_limit(300);
ini_set('memory_limit', '512M');

require_once dirname(__DIR__, 3) . '/config/config.php';
require_once dirname(__DIR__, 3) . '/src/Database.php';
require_once dirname(__DIR__, 3) . '/src/FalabellaClient.php';

$isCli = (php_sapi_name() === 'cli');

if (!$isCli) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
}

$startTime = microtime(true);

try {
    $db = Database::getInstance();

    // 1. Obtener todas las variantes únicas con su información de producto actual
    $sql = <<<SQL
        SELECT 
            si.id AS inventory_id,
            si.seller_sku,
            si.product_id,
            p.parent_sku AS current_parent_sku,
            p.title      AS current_title,
            p.brand      AS current_brand,
            p.category   AS current_category,
            p.image_url  AS current_image_url
        FROM store_inventory si
        LEFT JOIN products p ON p.id = si.product_id
        ORDER BY si.id ASC
    SQL;

    $rows = $db->fetchAll($sql);
    $totalRows = count($rows);

    $stats = [
        'total_inventory_checked' => $totalRows,
        'unique_parents_found'    => 0,
        'products_created'        => 0,
        'inventory_reassigned'    => 0,
        'orphaned_products_deleted' => 0,
    ];

    // Cache de SKU Padre => product_id en la BD
    $parentCache = [];
    $existingParents = $db->fetchAll('SELECT id, parent_sku FROM products');
    foreach ($existingParents as $ep) {
        $parentCache[strtoupper(trim($ep['parent_sku']))] = (int) $ep['id'];
    }

    $db->beginTransaction();

    $sqlInsertProduct = <<<SQL
        INSERT INTO products (parent_sku, model, title, brand, category, image_url)
        VALUES (:parent_sku, :model, :title, :brand, :category, :image_url)
        ON DUPLICATE KEY UPDATE
            model     = VALUES(model),
            title     = COALESCE(NULLIF(products.title, ''), VALUES(title)),
            brand     = COALESCE(products.brand, VALUES(brand)),
            category  = COALESCE(products.category, VALUES(category)),
            image_url = COALESCE(products.image_url, VALUES(image_url))
    SQL;

    $sqlUpdateInventory = 'UPDATE store_inventory SET product_id = :product_id WHERE id = :inventory_id';

    // Agrupar por parent calculado
    $calculatedParents = [];

    foreach ($rows as $row) {
        $invId     = (int) $row['inventory_id'];
        $sellerSku = trim((string) $row['seller_sku']);
        $currentP  = (int) ($row['product_id'] ?? 0);
        $title     = trim((string) ($row['current_title'] ?? ''));

        // Calcular el padre real
        $realParent = FalabellaClient::extractBaseParentSku($sellerSku, $title);
        if ($realParent === '') {
            $realParent = $sellerSku;
        }
        $realParentUpper = strtoupper($realParent);
        $calculatedParents[$realParentUpper] = true;

        // Asegurar que el producto maestro exista
        if (!isset($parentCache[$realParentUpper])) {
            $db->query($sqlInsertProduct, [
                ':parent_sku' => $realParentUpper,
                ':model'      => $realParentUpper,
                ':title'      => $title ?: ('Producto ' . $realParentUpper),
                ':brand'      => $row['current_brand'] ?: null,
                ':category'   => $row['current_category'] ?: null,
                ':image_url'  => $row['current_image_url'] ?: null,
            ]);

            $newProd = $db->fetchOne(
                'SELECT id FROM products WHERE parent_sku = :parent_sku',
                [':parent_sku' => $realParentUpper]
            );

            if ($newProd) {
                $targetProdId = (int) $newProd['id'];
                $parentCache[$realParentUpper] = $targetProdId;
                $stats['products_created']++;
            } else {
                continue;
            }
        } else {
            $targetProdId = $parentCache[$realParentUpper];
        }

        // Si el inventario estaba asociado a otro producto (ej. al producto 932 'C'), reasignarlo
        if ($currentP !== $targetProdId) {
            $db->query($sqlUpdateInventory, [
                ':product_id'   => $targetProdId,
                ':inventory_id' => $invId,
            ]);
            $stats['inventory_reassigned']++;
        }
    }

    // 2. Limpiar productos huérfanos (productos que ya no tienen ningún inventario asociado)
    //    Esto borra 'C', 'A', 'AM', etc.
    $deletedResult = $db->query(
        'DELETE FROM products WHERE id NOT IN (SELECT DISTINCT product_id FROM store_inventory)'
    );
    $stats['orphaned_products_deleted'] = $deletedResult->rowCount();

    $db->commit();

    $stats['unique_parents_found'] = count($parentCache);
    $elapsed = round(microtime(true) - $startTime, 2);

    $response = [
        'success'      => true,
        'message'      => "Reindexación completada con éxito en {$elapsed}s.",
        'stats'        => $stats,
        'elapsed_sec'  => $elapsed,
    ];

    if ($isCli) {
        echo json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
    } else {
        echo json_encode($response, JSON_UNESCAPED_UNICODE);
    }

} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollback();
    }
    error_log('[reindex_parents] Error: ' . $e->getMessage());

    $errResponse = [
        'success' => false,
        'message' => 'Error durante la reindexación: ' . $e->getMessage(),
    ];

    if ($isCli) {
        echo json_encode($errResponse, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
        exit(1);
    } else {
        http_response_code(500);
        echo json_encode($errResponse, JSON_UNESCAPED_UNICODE);
    }
}
