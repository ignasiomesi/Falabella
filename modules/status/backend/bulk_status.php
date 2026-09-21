<?php

declare(strict_types=1);

set_time_limit(0);
ini_set('memory_limit', '512M');
ignore_user_abort(true);

require_once dirname(__DIR__, 3) . '/config/config.php';
require_once dirname(__DIR__, 3) . '/src/Database.php';
require_once dirname(__DIR__, 3) . '/src/FalabellaFeedService.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Método no permitido. Usar POST.']);
    exit;
}

$startTime = microtime(true);

try {
    $raw = file_get_contents('php://input');
    $input = [];
    if ($raw) {
        $input = json_decode($raw, true) ?: [];
    }
    $input = array_merge($_POST, $input);

    $action = strtolower(trim((string) ($input['action'] ?? 'activate')));
    $validActions = ['activate', 'deactivate', 'deactivate_all', 'activate_all'];
    if (!in_array($action, $validActions, true)) {
        throw new InvalidArgumentException("Acción inválida: '{$action}'. Usar 'activate', 'deactivate', 'deactivate_all' o 'activate_all'.");
    }

    // Tiendas
    $storesInput = $input['stores'] ?? [];
    if (is_string($storesInput)) {
        $storesInput = json_decode($storesInput, true) ?: array_map('trim', explode(',', $storesInput));
    }
    if (!is_array($storesInput) || empty($storesInput)) {
        $storesInput = ['CrazyFamily', 'OfertasImperdibles', 'Abizi'];
    }

    $targetAccounts = [];
    foreach (FALABELLA_ACCOUNTS as $acc) {
        if (in_array($acc['name'], $storesInput, true)) {
            $targetAccounts[] = $acc;
        }
    }
    if (empty($targetAccounts)) {
        throw new InvalidArgumentException("No se seleccionó ninguna tienda válida.");
    }

    $db = Database::getInstance();
    $feedService = new FalabellaFeedService();

    $storeNames = array_column($targetAccounts, 'name');
    $storePlaceholders = implode(',', array_fill(0, count($storeNames), '?'));
    $dbStores = $db->fetchAll("SELECT id, name FROM stores WHERE name IN ($storePlaceholders)", $storeNames);
    $storeIdByName = array_column($dbStores, 'id', 'name');

    // ── Caso 1: Desactivación Masiva del Catálogo Completo ────────────────────
    if ($action === 'deactivate_all') {
        $confirmToken = trim((string) ($input['confirm_token'] ?? ''));
        if ($confirmToken !== 'DESACTIVAR_CATALOGO_CONFIRMAR' && $confirmToken !== 'CONFIRMAR') {
            throw new InvalidArgumentException("Token de confirmación incorrecto. Debes escribir 'CONFIRMAR'.");
        }

        $setZeroStock = !empty($input['set_zero_stock']); // Si es falso, preserva el stock existente
        $storeResults = [];
        $totalDeactivated = 0;

        foreach ($targetAccounts as $account) {
            $sName = $account['name'];
            $storeId = (int) ($storeIdByName[$sName] ?? 0);

            // Obtener todos los SKUs activos de esta tienda
            $activeRows = $db->fetchAll(
                'SELECT id, seller_sku FROM store_inventory WHERE store_id = :store_id AND status != "inactive"',
                [':store_id' => $storeId]
            );

            if (!empty($activeRows)) {
                // Actualizar BD local a inactivo (manteniendo stock salvo si se solicita en 0)
                if ($setZeroStock) {
                    $db->query(
                        'UPDATE store_inventory SET status = "inactive", stock = 0, last_synced_at = NOW() WHERE store_id = :store_id',
                        [':store_id' => $storeId]
                    );
                } else {
                    $db->query(
                        'UPDATE store_inventory SET status = "inactive", last_synced_at = NOW() WHERE store_id = :store_id',
                        [':store_id' => $storeId]
                    );
                }

                $skusList = array_column($activeRows, 'seller_sku');
                $feedResult = $feedService->dispatchBatchedStatusFeed(
                    $account,
                    $skusList,
                    'inactive',
                    $setZeroStock,
                    1000,
                    $storeId
                );

                $totalDeactivated += count($activeRows);

                $storeResults[] = [
                    'store'            => $sName,
                    'skus_deactivated' => count($activeRows),
                    'stock_kept'       => !$setZeroStock,
                    'batches_sent'     => $feedResult['batches_sent'],
                    'feed_ids'         => $feedResult['feed_ids'],
                    'feed_errors'      => $feedResult['errors'],
                ];
            } else {
                $storeResults[] = [
                    'store'            => $sName,
                    'skus_deactivated' => 0,
                    'stock_kept'       => true,
                    'batches_sent'     => 0,
                    'feed_ids'         => [],
                    'feed_errors'      => [],
                ];
            }
        }

        $durationMs = (int) round((microtime(true) - $startTime) * 1000);

        echo json_encode([
            'success'           => true,
            'action'            => 'deactivate_all',
            'total_deactivated' => $totalDeactivated,
            'stores_updated'    => $storeResults,
            'duration_ms'       => $durationMs,
            'message'           => "Catálogo desactivado con éxito. Se pusieron en inactivo {$totalDeactivated} productos en las tiendas seleccionadas.",
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ── Caso 1b: Activación Masiva del Catálogo Completo (Feriados / Reactivación) ─
    if ($action === 'activate_all') {
        $confirmToken = trim((string) ($input['confirm_token'] ?? ''));
        if ($confirmToken !== 'ACTIVAR_CATALOGO_CONFIRMAR' && $confirmToken !== 'CONFIRMAR') {
            throw new InvalidArgumentException("Token de confirmación incorrecto. Debes escribir 'CONFIRMAR'.");
        }

        // Si viene null o no numérico, NO se modifica el stock (se mantiene el existente)
        $stockQty = (isset($input['stock_qty']) && is_numeric($input['stock_qty'])) ? max(0, (int) $input['stock_qty']) : null;

        $storeResults = [];
        $totalActivated = 0;

        foreach ($targetAccounts as $account) {
            $sName = $account['name'];
            $storeId = (int) ($storeIdByName[$sName] ?? 0);

            // Obtener todos los SKUs de esta tienda
            $skuRows = $db->fetchAll(
                'SELECT id, seller_sku FROM store_inventory WHERE store_id = :store_id',
                [':store_id' => $storeId]
            );

            if (!empty($skuRows)) {
                // Actualizar BD local a activo (si stockQty es null, conserva el stock actual de cada producto)
                if ($stockQty !== null) {
                    $db->query(
                        'UPDATE store_inventory SET status = "active", stock = :stock, last_synced_at = NOW() WHERE store_id = :store_id',
                        [':store_id' => $storeId, ':stock' => $stockQty]
                    );
                } else {
                    $db->query(
                        'UPDATE store_inventory SET status = "active", last_synced_at = NOW() WHERE store_id = :store_id',
                        [':store_id' => $storeId]
                    );
                }

                $skusList = array_column($skuRows, 'seller_sku');
                $feedResult = $feedService->dispatchBatchedStatusFeed(
                    $account,
                    $skusList,
                    'active',
                    false,
                    1000,
                    $storeId,
                    $stockQty // Si es null, el XML solo envía Status=active manteniendo el stock en Falabella
                );

                $totalActivated += count($skuRows);

                $storeResults[] = [
                    'store'          => $sName,
                    'skus_activated' => count($skuRows),
                    'stock_assigned' => $stockQty ?? 'conservado_original',
                    'batches_sent'   => $feedResult['batches_sent'],
                    'feed_ids'       => $feedResult['feed_ids'],
                    'feed_errors'    => $feedResult['errors'],
                ];
            } else {
                $storeResults[] = [
                    'store'          => $sName,
                    'skus_activated' => 0,
                    'stock_assigned' => $stockQty ?? 'conservado_original',
                    'batches_sent'   => 0,
                    'feed_ids'       => [],
                    'feed_errors'    => [],
                ];
            }
        }

        $durationMs = (int) round((microtime(true) - $startTime) * 1000);

        $stockMsg = ($stockQty !== null) ? " con stock fijado en {$stockQty}" : " manteniendo el stock actual de cada producto";
        echo json_encode([
            'success'         => true,
            'action'          => 'activate_all',
            'total_activated' => $totalActivated,
            'stock_assigned'  => $stockQty ?? 'conservado_original',
            'stores_updated'  => $storeResults,
            'duration_ms'     => $durationMs,
            'message'         => "Catálogo activado con éxito. Se activaron {$totalActivated} productos{$stockMsg} en las tiendas seleccionadas y se despacharon los feeds a Falabella.",
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ── Caso 2: Activación o Desactivación por Lista de SKUs ──────────────────
    $rawSkus = $input['skus'] ?? '';
    if (is_string($rawSkus)) {
        // Separar por salto de línea, coma o tabulación
        $skuList = preg_split('/[\r\n,;\t]+/', $rawSkus);
    } elseif (is_array($rawSkus)) {
        $skuList = $rawSkus;
    } else {
        $skuList = [];
    }

    $cleanSkus = [];
    foreach ($skuList as $s) {
        $s = trim((string) $s);
        if ($s !== '') {
            $cleanSkus[strtoupper($s)] = $s; // preserva case original con deduplicación
        }
    }

    if (empty($cleanSkus)) {
        throw new InvalidArgumentException("No se proporcionó ningún SKU válido en la lista.");
    }

    $uniqueSkus = array_values($cleanSkus);
    $targetStatus = $action === 'activate' ? 'active' : 'inactive';
    $setZeroStock = ($action === 'deactivate'); // Si es desactivación, también fijar stock 0

    $storeResults = [];
    $totalAffected = 0;
    $unmatchedSkus = [];

    foreach ($targetAccounts as $account) {
        $sName = $account['name'];
        $storeId = (int) ($storeIdByName[$sName] ?? 0);

        // Buscar coincidencia en inventario de la tienda
        $placeholders = implode(',', array_fill(0, count($uniqueSkus), '?'));
        $sql = "SELECT id, seller_sku FROM store_inventory WHERE store_id = ? AND UPPER(seller_sku) IN ($placeholders)";
        $params = array_merge([$storeId], array_map('strtoupper', $uniqueSkus));
        $matches = $db->fetchAll($sql, $params);

        if (!empty($matches)) {
            $matchedIds = array_column($matches, 'id');
            $matchedSkus = array_column($matches, 'seller_sku');

            // Actualizar BD local
            $idPlaceholders = implode(',', array_fill(0, count($matchedIds), '?'));
            if ($setZeroStock) {
                $db->query(
                    "UPDATE store_inventory SET status = ?, stock = 0, last_synced_at = NOW() WHERE id IN ($idPlaceholders)",
                    array_merge([$targetStatus], $matchedIds)
                );
            } else {
                $db->query(
                    "UPDATE store_inventory SET status = ?, last_synced_at = NOW() WHERE id IN ($idPlaceholders)",
                    array_merge([$targetStatus], $matchedIds)
                );
            }

            // Despachar feed a Falabella
            $feedResult = $feedService->dispatchBatchedStatusFeed(
                $account,
                $matchedSkus,
                $targetStatus,
                $setZeroStock,
                1000,
                $storeId
            );

            $totalAffected += count($matches);

            $storeResults[] = [
                'store' => $sName,
                'skus_updated' => count($matches),
                'batches_sent' => $feedResult['batches_sent'],
                'feed_ids' => $feedResult['feed_ids'],
                'feed_errors' => $feedResult['errors'],
            ];
        } else {
            $storeResults[] = [
                'store' => $sName,
                'skus_updated' => 0,
                'batches_sent' => 0,
                'feed_ids' => [],
                'feed_errors' => [],
            ];
        }
    }

    $durationMs = (int) round((microtime(true) - $startTime) * 1000);

    echo json_encode([
        'success' => true,
        'action' => $action,
        'target_status' => $targetStatus,
        'unique_skus_sent' => count($uniqueSkus),
        'total_db_updated' => $totalAffected,
        'stores_updated' => $storeResults,
        'duration_ms' => $durationMs,
        'message' => "Operación '{$action}' ejecutada. Se actualizaron {$totalAffected} registros en BD y se despacharon los feeds a Falabella.",
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage(),
        'file' => basename($e->getFile()),
        'line' => $e->getLine(),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
}
