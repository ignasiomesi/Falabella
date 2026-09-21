<?php

declare(strict_types=1);

/**
 * bin/auto_sync.php — Runner de sincronización automática continua con Falabella.
 *
 * Puede usarse de 3 formas:
 *  1. Una sola ejecución incremental (para Cron o Task Scheduler):
 *     php bin/auto_sync.php
 *
 *  2. En modo demonio continuo (loop en segundo plano cada 15 minutos):
 *     php bin/auto_sync.php --daemon [intervalo_segundos]
 *
 *  3. Vía navegador o webhook GET:
 *     http://localhost/bin/auto_sync.php?key=falabella_sync_secret
 */

set_time_limit(0);
ini_set('memory_limit', '512M');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/FalabellaClient.php';

$isCli = (php_sapi_name() === 'cli');

if (!$isCli) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
}

$isDaemon = false;
$sleepInterval = 900; // 15 minutos por defecto

if ($isCli) {
    global $argv;
    if (in_array('--daemon', $argv ?? [], true)) {
        $isDaemon = true;
        foreach ($argv as $arg) {
            if (is_numeric($arg) && (int) $arg >= 60) {
                $sleepInterval = (int) $arg;
            }
        }
    }
}

function logMsg(string $msg, bool $isCli): void {
    $timestamp = date('Y-m-d H:i:s');
    $line = "[{$timestamp}] {$msg}\n";
    if ($isCli) {
        echo $line;
    } else {
        error_log("[FalabellaAutoSync] {$msg}");
    }
}

function runIncrementalSync(): array {
    $db = Database::getInstance();
    $client = new FalabellaClient();

    $report = [
        'success'   => true,
        'timestamp' => date('Y-m-d H:i:s'),
        'stores'    => [],
    ];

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

    // Cache de IDs
    $skuToIdCache = [];
    $existing = $db->fetchAll('SELECT id, parent_sku FROM products');
    foreach ($existing as $row) {
        $skuToIdCache[$row['parent_sku']] = (int) $row['id'];
    }

    foreach (FALABELLA_ACCOUNTS as $idx => $account) {
        $storeId = $idx + 1;
        $storeName = $account['name'];

        // Última sincronización para UpdatedAfter
        $lastSyncRow = $db->fetchOne(
            "SELECT created_at FROM sync_logs WHERE store_id = :store_id AND status = 'success' ORDER BY id DESC LIMIT 1",
            [':store_id' => $storeId]
        );
        $updatedAfter = $lastSyncRow && !empty($lastSyncRow['created_at'])
            ? date('Y-m-d\TH:i:s', strtotime($lastSyncRow['created_at']) - 600)
            : null;

        $storeFetched = 0;
        $storeUpserted = 0;
        $offset = 0;
        $pageLimit = defined('FALABELLA_SYNC_LIMIT') ? FALABELLA_SYNC_LIMIT : 500;

        try {
            do {
                $page = $client->getProducts($account, $offset, $updatedAfter);
                $rawList = $page['products'] ?? [];
                $fetchedCount = count($rawList);

                if ($fetchedCount === 0) {
                    break;
                }

                $storeFetched += $fetchedCount;
                $db->beginTransaction();

                try {
                    foreach ($rawList as $rawProduct) {
                        $p = $client->normalizeProduct($rawProduct);
                        if ($p['parent_sku'] === '') continue;

                        $parentSku = $p['base_parent_sku'] ?: $p['parent_sku'];
                        if ($parentSku === '') continue;

                        $db->query($sqlUpsertProduct, [
                            ':parent_sku' => $parentSku,
                            ':model'      => $p['model'] ?: $parentSku,
                            ':title'      => $p['title'],
                            ':brand'      => $p['brand'] ?: null,
                            ':category'   => $p['category'] ?: null,
                            ':image_url'  => $p['image_url'],
                        ]);

                        if (!isset($skuToIdCache[$parentSku])) {
                            $prod = $db->fetchOne('SELECT id FROM products WHERE parent_sku = :p', [':p' => $parentSku]);
                            if ($prod) {
                                $skuToIdCache[$parentSku] = (int) $prod['id'];
                            }
                        }

                        $productId = $skuToIdCache[$parentSku] ?? null;
                        if (!$productId) continue;

                        $db->query($sqlUpsertInventory, [
                            ':store_id'      => $storeId,
                            ':product_id'    => $productId,
                            ':seller_sku'    => $p['seller_sku'],
                            ':shop_sku'      => $p['shop_sku'] ?: null,
                            ':falabella_url' => $p['falabella_url'] ?: null,
                            ':stock'         => $p['stock'],
                            ':regular_price' => $p['regular_price'],
                            ':sale_price'    => $p['sale_price'],
                            ':status'        => $p['status'],
                            ':content_score' => $p['content_score'],
                            ':qc_status'     => $p['qc_status'],
                        ]);

                        $storeUpserted++;
                    }
                    $db->commit();
                } catch (Throwable $e) {
                    $db->rollback();
                    throw $e;
                }

                $offset += $pageLimit;
                if ($fetchedCount < $pageLimit) break;

            } while ($fetchedCount >= $pageLimit);

            // Registrar log de éxito
            $db->query(
                "INSERT INTO sync_logs (store_id, total_fetched, total_upserted, total_errors, status, notes)
                 VALUES (:store_id, :fetched, :upserted, 0, 'success', NULL)",
                [
                    ':store_id'  => $storeId,
                    ':fetched'   => $storeFetched,
                    ':upserted'  => $storeUpserted,
                ]
            );

            $report['stores'][$storeName] = [
                'status'   => 'ok',
                'fetched'  => $storeFetched,
                'upserted' => $storeUpserted,
            ];

        } catch (Throwable $err) {
            $report['stores'][$storeName] = [
                'status'  => 'error',
                'message' => $err->getMessage(),
            ];
            $db->query(
                "INSERT INTO sync_logs (store_id, total_fetched, total_upserted, total_errors, status, notes)
                 VALUES (:store_id, :fetched, :upserted, 1, 'error', :msg)",
                [
                    ':store_id'  => $storeId,
                    ':fetched'   => $storeFetched,
                    ':upserted'  => $storeUpserted,
                    ':msg'       => $err->getMessage(),
                ]
            );
        }
    }

    return $report;
}

// ── Bucle de ejecución ───────────────────────────────────────────────────────

if ($isDaemon) {
    logMsg("Iniciando servicio continuo de sincronización Falabella (intervalo: {$sleepInterval}s)...", true);

    while (true) {
        logMsg("Ejecutando ciclo de sincronización incremental...", true);
        $res = runIncrementalSync();
        foreach ($res['stores'] as $sName => $sData) {
            if ($sData['status'] === 'ok') {
                logMsg("  [{$sName}] ✓ Actualizados: {$sData['upserted']} productos (detectados: {$sData['fetched']}).", true);
            } else {
                logMsg("  [{$sName}] ✗ Error: {$sData['message']}", true);
            }
        }
        logMsg("Ciclo completado. Esperando {$sleepInterval} segundos hasta la próxima verificación...", true);
        sleep($sleepInterval);
    }
} else {
    $res = runIncrementalSync();
    if ($isCli) {
        echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
    } else {
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
    }
}
