<?php

declare(strict_types=1);

/**
 * sync.php — Sincronización del catálogo multi-tienda.
 *
 * Flujo:
 *  1. Para cada cuenta configurada (o la seleccionada vía ?store=X):
 *     a. Upsert de la tienda en `stores`.
 *     b. Descarga paginada directa con upsert por lotes/páginas.
 *     c. Registra resultado en `sync_logs`.
 *  2. Devuelve JSON con el resumen detallado.
 */

// Evitar límites de tiempo en tareas de sincronización masiva
set_time_limit(0);
ini_set('memory_limit', '512M');

// ── Bootstrap ────────────────────────────────────────────────────────────────

require_once dirname(__DIR__, 3) . '/config/config.php';
require_once dirname(__DIR__, 3) . '/src/Database.php';
require_once dirname(__DIR__, 3) . '/src/FalabellaClient.php';

$isCli = (php_sapi_name() === 'cli');

if (!$isCli) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');

    // Permitir POST normal o GET si viene con parámetro cron=1
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' && empty($_GET['cron'])) {
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => 'Método no permitido. Usar POST o CLI.']);
        exit;
    }
}

$startTime = microtime(true);

$db     = Database::getInstance();
$client = new FalabellaClient();

// Leer tienda específica si se envía ?store=0|1|2 o ?store=Nombre
$targetStore = $_GET['store'] ?? null;
if ($targetStore === null) {
    $rawInput = file_get_contents('php://input');
    if ($rawInput) {
        $body = json_decode($rawInput, true);
        if (is_array($body) && isset($body['store'])) {
            $targetStore = $body['store'];
        }
    }
}

$accountsToProcess = [];
if ($targetStore !== null && $targetStore !== '' && $targetStore !== 'all') {
    if (is_numeric($targetStore)) {
        $idx = (int) $targetStore;
        if (isset(FALABELLA_ACCOUNTS[$idx])) {
            $accountsToProcess[] = FALABELLA_ACCOUNTS[$idx];
        }
    } else {
        foreach (FALABELLA_ACCOUNTS as $acc) {
            if (strcasecmp($acc['name'], (string) $targetStore) === 0) {
                $accountsToProcess[] = $acc;
                break;
            }
        }
    }
}

// Si no se filtró una tienda válida, procesar todas
if (empty($accountsToProcess)) {
    $accountsToProcess = FALABELLA_ACCOUNTS;
}

$report = [
    'success'          => true,
    'stores_processed' => 0,
    'products_fetched' => 0,
    'products_upserted'=> 0,
    'errors'           => 0,
    'store_details'    => [],
    'duration_ms'      => 0,
];

// ── Sentencias SQL preparadas ────────────────────────────────────────────────

$sqlUpsertStore = <<<SQL
    INSERT INTO stores (name, user_id, api_key_hash)
    VALUES (:name, :user_id, :api_key_hash)
    ON DUPLICATE KEY UPDATE
        name         = VALUES(name),
        api_key_hash = VALUES(api_key_hash),
        is_active    = 1
SQL;

$sqlUpsertProduct = <<<SQL
    INSERT INTO products (parent_sku, model, title, brand, category, image_url)
    VALUES (:parent_sku, :model, :title, :brand, :category, :image_url)
    ON DUPLICATE KEY UPDATE
        model      = COALESCE(NULLIF(VALUES(model),     ''), model),
        title      = COALESCE(NULLIF(VALUES(title),     ''), title),
        brand      = COALESCE(NULLIF(VALUES(brand),     ''), brand),
        category   = COALESCE(NULLIF(VALUES(category),  ''), category),
        image_url  = COALESCE(NULLIF(VALUES(image_url), ''), image_url),
        updated_at = CURRENT_TIMESTAMP
SQL;

$sqlUpsertInventory = <<<SQL
    INSERT INTO store_inventory
        (store_id, product_id, seller_sku, shop_sku, falabella_url, stock, regular_price, sale_price, status, content_score, qc_status)
    VALUES
        (:store_id, :product_id, :seller_sku, :shop_sku, :falabella_url, :stock, :regular_price, :sale_price, :status, :content_score, :qc_status)
    ON DUPLICATE KEY UPDATE
        shop_sku       = COALESCE(NULLIF(VALUES(shop_sku), ''), shop_sku),
        falabella_url  = COALESCE(NULLIF(VALUES(falabella_url), ''), falabella_url),
        stock          = VALUES(stock),
        regular_price  = VALUES(regular_price),
        sale_price     = VALUES(sale_price),
        status         = VALUES(status),
        content_score  = COALESCE(VALUES(content_score), store_inventory.content_score),
        qc_status      = COALESCE(VALUES(qc_status), store_inventory.qc_status),
        last_synced_at = CURRENT_TIMESTAMP
SQL;

// Pre-cargar caché de SKU padre => ID de producto en memoria para evitar consultas repetitivas
$skuToIdCache = [];
try {
    $existing = $db->fetchAll('SELECT id, parent_sku FROM products');
    foreach ($existing as $row) {
        $skuToIdCache[$row['parent_sku']] = (int) $row['id'];
    }
} catch (Throwable $e) {
    // Si la tabla está vacía o falla, continuará buscando sobre la marcha
}

// ── Procesar cada cuenta ─────────────────────────────────────────────────────

foreach ($accountsToProcess as $account) {
    $storeDetail = [
        'store'    => $account['name'],
        'fetched'  => 0,
        'upserted' => 0,
        'errors'   => 0,
        'status'   => 'ok',
        'message'  => '',
    ];

    $storeId = null;

    try {
        // 1. Upsert tienda
        $db->query($sqlUpsertStore, [
            ':name'         => $account['name'],
            ':user_id'      => $account['user_id'],
            ':api_key_hash' => hash('sha256', $account['api_key']),
        ]);

        $store = $db->fetchOne(
            'SELECT id FROM stores WHERE user_id = :user_id',
            [':user_id' => $account['user_id']]
        );

        if (!$store) {
            throw new RuntimeException("No se pudo registrar la tienda: {$account['name']}");
        }

        $storeId = (int) $store['id'];

        // 2. Descarga y guardado por páginas de FALABELLA_SYNC_LIMIT productos
        $isSinglePage = isset($_GET['offset']);
        $offset = $isSinglePage ? (int) $_GET['offset'] : 0;
        $pageLimit = defined('FALABELLA_SYNC_LIMIT') ? FALABELLA_SYNC_LIMIT : 500;

        // Determinar si es sincronización forzada o incremental
        $isForce = !empty($_GET['force']) || !empty($_POST['force']);
        $isIncremental = !$isForce;
        $updatedAfter = null;

        // Si el cliente ya viene paginando, respeta el updated_after del primer lote
        if (isset($_GET['updated_after'])) {
            $val = trim((string) $_GET['updated_after']);
            $updatedAfter = ($val === '' || $val === 'null') ? null : $val;
            $isIncremental = ($updatedAfter !== null);
        } elseif ($isIncremental && $offset === 0) {
            // Solo evaluar incremental en offset 0
            // Debe existir un log de éxito previo en sync_logs Y un inventario cargado
            $invCount = (int) ($db->fetchOne(
                "SELECT COUNT(*) AS c FROM store_inventory WHERE store_id = :store_id",
                [':store_id' => $storeId]
            )['c'] ?? 0);

            if ($invCount > 2000) {
                $lastSyncRow = $db->fetchOne(
                    "SELECT created_at FROM sync_logs WHERE store_id = :store_id AND status = 'success' ORDER BY id DESC LIMIT 1",
                    [':store_id' => $storeId]
                );
                $lastTime = $lastSyncRow['created_at'] ?? null;
                if ($lastTime) {
                    $updatedAfter = date('Y-m-d\TH:i:s', strtotime($lastTime) - 600);
                }
            }
        }

        $stmtUpsertProduct   = $db->getPdo()->prepare($sqlUpsertProduct);
        $stmtFindProduct     = $db->getPdo()->prepare('SELECT id FROM products WHERE parent_sku = :parent_sku');
        $stmtUpsertInventory = $db->getPdo()->prepare($sqlUpsertInventory);

        $pageTotalCount = 0;

        do {
            $page = $client->getProducts($account, $offset, $updatedAfter);
            $rawList = $page['products'] ?? [];
            $fetchedCount = count($rawList);
            $pageTotalCount = $page['total_count'] ?? 0;

            if ($fetchedCount === 0) {
                if ($isSinglePage) {
                    try {
                        $db->query(
                            "INSERT INTO sync_logs (store_id, total_fetched, total_upserted, total_errors, status, notes)
                             VALUES (:store_id, 0, 0, 0, 'success', :notes)",
                            [
                                ':store_id' => $storeId,
                                ':notes'    => $isIncremental ? 'Sync incremental al día (sin cambios)' : 'Sync completo finalizado',
                            ]
                        );
                    } catch (Throwable $t) {}

                    http_response_code(200);
                    echo json_encode([
                        'success'       => true,
                        'store_id'      => $targetStore,
                        'store_name'    => $account['name'],
                        'offset'        => $offset,
                        'fetched'       => 0,
                        'upserted'      => 0,
                        'has_more'      => false,
                        'next_offset'   => $offset,
                        'total_count'   => $pageTotalCount,
                        'incremental'   => $isIncremental,
                        'updated_after' => $updatedAfter,
                    ], JSON_UNESCAPED_UNICODE);
                    exit;
                }
                break;
            }

            $storeDetail['fetched'] += $fetchedCount;
            $report['products_fetched'] += $fetchedCount;
            $upsertedThisPage = 0;

            // Procesar la página en una mini-transacción
            $db->beginTransaction();

            try {
                foreach ($rawList as $rawProduct) {
                    $p = $client->normalizeProduct($rawProduct);

                    if ($p['parent_sku'] === '') {
                        continue;
                    }

                    $parentSku = $p['base_parent_sku'] ?: $p['parent_sku'];

                    if ($parentSku === '') {
                        continue;
                    }

                    // Upsert producto maestro
                    $stmtUpsertProduct->execute([
                        ':parent_sku' => $parentSku,
                        ':model'      => $p['model']     ?: $parentSku,
                        ':title'      => $p['title'],
                        ':brand'      => $p['brand']     ?: null,
                        ':category'   => $p['category']  ?: null,
                        ':image_url'  => $p['image_url'],
                    ]);

                    // Resolver ID del producto
                    if (!isset($skuToIdCache[$parentSku])) {
                        $stmtFindProduct->execute([':parent_sku' => $parentSku]);
                        $prod = $stmtFindProduct->fetch(PDO::FETCH_ASSOC);
                        if ($prod) {
                            $skuToIdCache[$parentSku] = (int) $prod['id'];
                        }
                    }

                    $productId = $skuToIdCache[$parentSku] ?? null;
                    if (!$productId) {
                        continue;
                    }

                    // Upsert inventario con content_score y qc_status
                    $stmtUpsertInventory->execute([
                        ':store_id'      => $storeId,
                        ':product_id'    => $productId,
                        ':seller_sku'    => $p['seller_sku'],
                        ':shop_sku'      => $p['shop_sku']     ?: null,
                        ':falabella_url' => $p['falabella_url'] ?: null,
                        ':stock'         => $p['stock'],
                        ':regular_price' => $p['regular_price'],
                        ':sale_price'    => $p['sale_price'],
                        ':status'        => $p['status'],
                        ':content_score' => $p['content_score'],
                        ':qc_status'     => $p['qc_status'],
                    ]);

                    $storeDetail['upserted']++;
                    $report['products_upserted']++;
                    $upsertedThisPage++;
                }

                $db->commit();
            } catch (Throwable $pageErr) {
                $db->rollback();
                $storeDetail['errors']++;
                $report['errors']++;
                error_log("[sync] Error en página offset {$offset} de {$account['name']}: " . $pageErr->getMessage());
            }

            if ($isSinglePage) {
                $hasMore = ($fetchedCount >= $pageLimit);

                // Si terminó esta tienda (no hay más páginas), registrar en sync_logs
                if (!$hasMore) {
                    try {
                        $db->query(
                            "INSERT INTO sync_logs (store_id, total_fetched, total_upserted, total_errors, status, notes)
                             VALUES (:store_id, :fetched, :upserted, :errors, :status, :notes)",
                            [
                                ':store_id'  => $storeId,
                                ':fetched'   => $storeDetail['fetched'],
                                ':upserted'  => $storeDetail['upserted'],
                                ':errors'    => $storeDetail['errors'],
                                ':status'    => $storeDetail['errors'] > 0 ? 'partial' : 'success',
                                ':notes'     => $isIncremental ? 'Sync incremental completado' : 'Sync completo completado',
                            ]
                        );
                    } catch (Throwable $ignore) {}
                }

                http_response_code(200);
                echo json_encode([
                    'success'       => true,
                    'store_id'      => $targetStore,
                    'store_name'    => $account['name'],
                    'offset'        => $offset,
                    'fetched'       => $fetchedCount,
                    'upserted'      => $upsertedThisPage,
                    'has_more'      => $hasMore,
                    'next_offset'   => $offset + $fetchedCount,
                    'total_count'   => $pageTotalCount,
                    'incremental'   => $isIncremental,
                    'updated_after' => $updatedAfter,
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $offset += $pageLimit;
            unset($rawList, $page);

            if ($fetchedCount < $pageLimit) {
                break;
            }

        } while (true);

    } catch (Throwable $e) {
        $storeDetail['status']  = 'error';
        $storeDetail['message'] = $e->getMessage();
        $report['success'] = false;
        $report['errors']++;
        error_log("[sync][store_error] {$account['name']}: " . $e->getMessage());
    }

    $report['stores_processed']++;
    $report['store_details'][] = $storeDetail;

    // Registrar en sync_logs
    try {
        $db->query(
            <<<SQL
                INSERT INTO sync_logs (store_id, total_fetched, total_upserted, total_errors, status, notes)
                VALUES (:store_id, :fetched, :upserted, :errors, :status, :notes)
            SQL,
            [
                ':store_id' => $storeId,
                ':fetched'  => $storeDetail['fetched'],
                ':upserted' => $storeDetail['upserted'],
                ':errors'   => $storeDetail['errors'],
                ':status'   => $storeDetail['status'] === 'ok' ? 'success' : 'error',
                ':notes'    => $storeDetail['message'] ?: null,
            ]
        );
    } catch (Throwable $logErr) {
        error_log("[sync][log_error]: " . $logErr->getMessage());
    }
}

$report['duration_ms'] = (int) round((microtime(true) - $startTime) * 1000);

http_response_code($report['success'] ? 200 : 207);
echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
