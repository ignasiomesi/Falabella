<?php

declare(strict_types=1);

set_time_limit(0);
ini_set('memory_limit', '512M');

require_once dirname(__DIR__, 3) . '/config/config.php';
require_once dirname(__DIR__, 3) . '/src/Database.php';
require_once dirname(__DIR__, 3) . '/src/FalabellaFeedService.php';
require_once dirname(__DIR__, 3) . '/src/SpreadsheetParser.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Método no permitido. Usar POST.']);
    exit;
}

$startTime = microtime(true);

try {
    // 1. Validar subida del archivo
    if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        $errorCode = $_FILES['file']['error'] ?? 'desconocido';
        throw new InvalidArgumentException("Error al subir archivo (Código: {$errorCode})");
    }

    $fileTmpPath = $_FILES['file']['tmp_name'];
    $fileName    = $_FILES['file']['name'];
    $fileSize    = (int) $_FILES['file']['size'];

    if ($fileSize === 0) {
        throw new InvalidArgumentException("El archivo subido está vacío.");
    }

    // 2. Parsear tiendas seleccionadas
    $storesInput = $_POST['stores'] ?? [];
    if (is_string($storesInput)) {
        $storesInput = json_decode($storesInput, true) ?: array_map('trim', explode(',', $storesInput));
    }
    if (!is_array($storesInput) || empty($storesInput)) {
        $storesInput = ['CrazyFamily', 'OfertasImperdibles', 'Abizi'];
    }

    // Mapear cuentas configuradas
    $targetAccounts = [];
    foreach (FALABELLA_ACCOUNTS as $acc) {
        if (in_array($acc['name'], $storesInput, true)) {
            $targetAccounts[] = $acc;
        }
    }

    if (empty($targetAccounts)) {
        throw new InvalidArgumentException("No se seleccionó ninguna tienda válida.");
    }

    // 3. Parsear archivo CSV o Excel
    $rows = SpreadsheetParser::parse($fileTmpPath, $fileName);
    $totalRows = count($rows);

    if ($totalRows === 0) {
        throw new RuntimeException("No se pudieron leer registros del archivo.");
    }

    // 4. Identificar dinámicamente columnas de SKU y Stock
    $firstRow = reset($rows);
    $headers = array_keys($firstRow);

    $skuKey   = null;
    $stockKey = null;

    // Normalizador de cabeceras para búsqueda difusa
    $normalizeHeader = static function (string $h): string {
        $h = mb_strtolower(trim($h), 'UTF-8');
        $h = strtr($h, [
            'á'=>'a', 'é'=>'e', 'í'=>'i', 'ó'=>'o', 'ú'=>'u',
            'Á'=>'A', 'É'=>'E', 'Í'=>'I', 'Ó'=>'O', 'Ú'=>'U',
        ]);
        return preg_replace('/[^a-z0-9]/', '', $h);
    };

    $headerMap = [];
    foreach ($headers as $h) {
        $headerMap[$normalizeHeader($h)] = $h;
    }

    // Búsqueda de columna de SKU
    $skuCandidates = ['sku', 'sellersku', 'variante', 'codigodebarras', 'codigobarras', 'codigo'];
    foreach ($skuCandidates as $cand) {
        if (isset($headerMap[$cand])) {
            $skuKey = $headerMap[$cand];
            break;
        }
    }

    // Búsqueda de columna de Stock
    $stockCandidates = ['cantidaddisponible', 'stock', 'cantidad', 'cantidaddespachar', 'qty', 'porrecibir'];
    foreach ($stockCandidates as $cand) {
        if (isset($headerMap[$cand])) {
            $stockKey = $headerMap[$cand];
            break;
        }
    }

    // Fallbacks si las cabeceras tienen nombres ligeramente distintos
    if (!$skuKey) {
        foreach ($headerMap as $norm => $orig) {
            if (str_contains($norm, 'sku') || str_contains($norm, 'variante')) {
                $skuKey = $orig;
                break;
            }
        }
    }

    if (!$stockKey) {
        foreach ($headerMap as $norm => $orig) {
            if (str_contains($norm, 'disponible') || str_contains($norm, 'stock') || str_contains($norm, 'cant')) {
                $stockKey = $orig;
                break;
            }
        }
    }

    if (!$skuKey || !$stockKey) {
        throw new RuntimeException(
            "No se pudieron detectar las columnas requeridas de SKU y Stock. Cabeceras detectadas: " . implode(', ', $headers)
        );
    }

    // 5. Cargar inventario local de las tiendas seleccionadas para cruce
    $db = Database::getInstance();
    $storePlaceholders = implode(',', array_fill(0, count($targetAccounts), '?'));
    $storeNames = array_column($targetAccounts, 'name');

    $sqlStores = "SELECT id, name, user_id FROM stores WHERE name IN ($storePlaceholders)";
    $dbStores = $db->fetchAll($sqlStores, $storeNames);

    $storeIdByName = [];
    foreach ($dbStores as $st) {
        $storeIdByName[$st['name']] = (int) $st['id'];
    }

    // Mapear inventario existente: [store_name][seller_sku_normalizado] => id
    $inventoryMap = [];
    if (!empty($dbStores)) {
        $storeIds = array_values($storeIdByName);
        $idPlaceholders = implode(',', array_fill(0, count($storeIds), '?'));
        $invRows = $db->fetchAll(
            "SELECT id, store_id, seller_sku, stock FROM store_inventory WHERE store_id IN ($idPlaceholders)",
            $storeIds
        );

        $idToName = array_flip($storeIdByName);
        foreach ($invRows as $r) {
            $sName = $idToName[(int) $r['store_id']] ?? '';
            if ($sName !== '') {
                $cleanSku = strtoupper(trim($r['seller_sku']));
                $inventoryMap[$sName][$cleanSku] = [
                    'id'            => (int) $r['id'],
                    'seller_sku'    => $r['seller_sku'],
                    'current_stock' => (int) $r['stock'],
                ];
            }
        }
    }

    // 6. Procesar filas del archivo
    $fileItems = []; // SKU => stock
    $seenSkus = [];

    foreach ($rows as $row) {
        $skuRaw = trim((string) ($row[$skuKey] ?? ''));
        if ($skuRaw === '') {
            continue;
        }

        $stockRaw = $row[$stockKey] ?? '0';
        // Limpiar número (remover puntos de miles, comas decimales)
        $cleanNum = preg_replace('/[^\d]/', '', (string)$stockRaw);
        $stock = $cleanNum !== '' ? (int)$cleanNum : 0;

        $fileItems[] = [
            'sku'      => $skuRaw,
            'norm_sku' => strtoupper($skuRaw),
            'quantity' => $stock,
        ];
        $seenSkus[strtoupper($skuRaw)] = true;
    }

    // 7. Aplicar actualización en BD local y agrupar por tienda para despachar feeds
    $feedService = new FalabellaFeedService();
    $storeResults = [];
    $totalMatchesAll = 0;
    $omittedSkusMap = [];

    $sqlStockUpdate = 'UPDATE store_inventory SET stock = :stock, last_synced_at = NOW() WHERE id = :id';

    foreach ($targetAccounts as $account) {
        $sName = $account['name'];
        $storeId = $storeIdByName[$sName] ?? null;
        $storeInv = $inventoryMap[$sName] ?? [];

        $storeMatches = 0;
        $itemsToFeedMap = [];

        foreach ($fileItems as $item) {
            $norm = $item['norm_sku'];

            // Candidatos de búsqueda flexible (prioridad):
            // 1. Coincidencia exacta
            // 2. Prefijo Ripholia (101-1-L -> RIP-101-1-L)
            // 3. Sin prefijo Ripholia si ya venía con él (RIP-101-1-L -> 101-1-L)
            // 4. Prefijo Lady Genny (C-333 -> L-C-333 o L-C-333 -> C-333)
            $candidates = [
                $norm,
                'RIP-' . $norm,
            ];
            if (str_starts_with($norm, 'RIP-')) {
                $candidates[] = substr($norm, 4);
            }
            if (str_starts_with($norm, 'L-')) {
                $candidates[] = substr($norm, 2);
            } else {
                $candidates[] = 'L-' . $norm;
            }

            $matchedRecord = null;
            foreach ($candidates as $cand) {
                if (isset($storeInv[$cand])) {
                    $matchedRecord = $storeInv[$cand];
                    break;
                }
            }

            if ($matchedRecord !== null) {
                $invId = $matchedRecord['id'];
                $matchedSellerSku = $matchedRecord['seller_sku'];

                $db->query($sqlStockUpdate, [
                    ':stock' => $item['quantity'],
                    ':id'    => $invId,
                ]);

                // Si también existe su gemelo L- en la misma tienda, actualizarlo también
                $cleanBase = str_starts_with($matchedSellerSku, 'L-') ? substr($matchedSellerSku, 2) : ('L-' . $matchedSellerSku);
                $mirrorNorm = strtoupper(trim($cleanBase));
                $mirrorMatched = $storeInv[$mirrorNorm] ?? null;

                if ($mirrorMatched !== null && $mirrorMatched['id'] !== $invId) {
                    $db->query($sqlStockUpdate, [
                        ':stock' => $item['quantity'],
                        ':id'    => $mirrorMatched['id'],
                    ]);
                }

                // Despachar a Falabella usando ÚNICAMENTE el seller_sku real registrado en la tienda
                $itemsToFeedMap[$matchedSellerSku] = [
                    'seller_sku' => $matchedSellerSku,
                    'quantity'   => $item['quantity'],
                ];
                if ($mirrorMatched !== null && $mirrorMatched['seller_sku'] !== $matchedSellerSku) {
                    $itemsToFeedMap[$mirrorMatched['seller_sku']] = [
                        'seller_sku' => $mirrorMatched['seller_sku'],
                        'quantity'   => $item['quantity'],
                    ];
                }

                $storeMatches++;
            } else {
                $omittedSkusMap[$item['sku']] = true;
            }
        }

        $totalMatchesAll += $storeMatches;
        $itemsToFeed = array_values($itemsToFeedMap);

        // Despachar Feed a Falabella si hay ítems
        $feedResult = [
            'total_items'  => 0,
            'batches_sent' => 0,
            'feed_ids'     => [],
            'errors'       => [],
        ];

        if (!empty($itemsToFeed)) {
            $feedResult = $feedService->dispatchBatchedStockFeed($account, $itemsToFeed, 1000, $storeId);
        }

        $storeResults[] = [
            'store'            => $sName,
            'stock_updated_db' => $storeMatches,
            'batches_sent'     => $feedResult['batches_sent'],
            'feed_ids'         => $feedResult['feed_ids'],
            'feed_errors'      => $feedResult['errors'],
        ];
    }

    $omittedSkus = array_keys($omittedSkusMap);

    $durationMs = (int) round((microtime(true) - $startTime) * 1000);

    echo json_encode([
        'success'         => true,
        'filename'        => $fileName,
        'detected_columns'=> [
            'sku_column'   => $skuKey,
            'stock_column' => $stockKey,
        ],
        'total_rows_read' => $totalRows,
        'unique_skus'     => count($seenSkus),
        'matches_found'   => $totalMatchesAll,
        'skus_omitted'    => count($omittedSkus),
        'omitted_sample'  => array_slice($omittedSkus, 0, 20),
        'stores_updated'  => $storeResults,
        'duration_ms'     => $durationMs,
        'message'         => "Archivo procesado con éxito. Se actualizaron {$totalMatchesAll} registros y se despacharon los feeds a Falabella.",
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error'   => $e->getMessage(),
        'file'    => basename($e->getFile()),
        'line'    => $e->getLine(),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
}
