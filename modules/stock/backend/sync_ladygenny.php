<?php

declare(strict_types=1);

set_time_limit(0);
ini_set('memory_limit', '512M');

require_once dirname(__DIR__, 3) . '/config/config.php';
require_once dirname(__DIR__, 3) . '/src/Database.php';
require_once dirname(__DIR__, 3) . '/src/FalabellaFeedService.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

$startTime = microtime(true);

try {
    // 1. Parámetros de petición (POST o GET)
    $input = [];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $raw = file_get_contents('php://input');
        if ($raw) {
            $input = json_decode($raw, true) ?: [];
        }
        $input = array_merge($_POST, $input);
    } else {
        $input = $_GET;
    }

    $isDryRun = !empty($input['dry_run']) || !empty($input['check_only']);
    $singleModelCheck = trim((string) ($input['check_model'] ?? ''));

    // Tiendas seleccionadas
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
        $targetAccounts = FALABELLA_ACCOUNTS;
    }

    // 2. Scraping de Lady Genny con cURL
    $scrapeUrl = 'https://www.ladygenny.com/productos-agotados-0/';

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $scrapeUrl,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT        => 45,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
        CURLOPT_HTTPHEADER     => [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'Accept-Language: es-CL,es;q=0.9,en;q=0.8',
        ],
    ]);

    $html = (string) curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($html === '' || $curlErr !== '') {
        throw new RuntimeException("Error al conectar con Lady Genny ({$scrapeUrl}): {$curlErr}");
    }

    if ($httpCode >= 400) {
        throw new RuntimeException("Lady Genny respondió con error HTTP {$httpCode}");
    }

    // 3. Parsear tabla de agotados con DOMDocument y DOMXPath
    $dom = new DOMDocument();
    @$dom->loadHTML($html);
    $xpath = new DOMXPath($dom);

    $outOfStockModels = []; // Mapa de modelo en mayúsculas => detalle
    $tableRows = $xpath->query('//table//tr');

    if ($tableRows && $tableRows->length > 0) {
        foreach ($tableRows as $tr) {
            if (!($tr instanceof DOMElement)) {
                continue;
            }
            $tds = $tr->getElementsByTagName('td');
            if ($tds->length >= 3) {
                $skuCol     = trim($tds->item(0)->textContent);
                $productCol = trim($tds->item(1)->textContent);
                $statusCol  = trim($tds->item(2)->textContent);
                $detailsCol = $tds->length >= 4 ? trim($tds->item(3)->textContent) : '';

                if ($skuCol !== '' && strcasecmp($statusCol, 'Agotado') === 0) {
                    $normSku = strtoupper($skuCol);
                    $outOfStockModels[$normSku] = [
                        'model'   => $skuCol,
                        'product' => $productCol,
                        'details' => $detailsCol,
                    ];
                }
            }
        }
    }

    // Si XPath no encontró filas (fallback por regex)
    if (empty($outOfStockModels)) {
        if (preg_match_all('/<tr[^>]*>\s*<td[^>]*>(.*?)<\/td>\s*<td[^>]*>(.*?)<\/td>\s*<td[^>]*>.*?Agotado.*?<\/td>/is', $html, $m)) {
            foreach ($m[1] as $idx => $rawCode) {
                $c = strtoupper(trim(strip_tags($rawCode)));
                if ($c !== '' && $c !== 'SKU') {
                    $outOfStockModels[$c] = [
                        'model'   => $c,
                        'product' => trim(strip_tags($m[2][$idx] ?? '')),
                    ];
                }
            }
        }
    }

    $totalAgotadosWeb = count($outOfStockModels);

    // ── Diccionario de colores (Nombre en web => Códigos de 3 letras en SKU) ──
    $colorMap = [
        'NEGRO'      => ['NEG'],
        'BLANCO'     => ['BLA'],
        'AZUL'       => ['AZU'],
        'ROSA'       => ['ROS'],
        'ROSADO'     => ['ROS'],
        'ROJO'       => ['ROJ'],
        'CELESTE'    => ['CEL'],
        'CALIPSO'    => ['CAL'],
        'TURQUESA'   => ['TUR'],
        'FUCSIA'     => ['FUC'],
        'LILA'       => ['LIL'],
        'MORADO'     => ['MOR'],
        'MENTA'      => ['MEN'],
        'AQUA'       => ['AQU'],
        'MELANGE'    => ['MEL'],
        'GRIS'       => ['GRI', 'MEL'],
        'PRINT'      => ['PRI'],
        'BURDEO'     => ['BUR'],
        'DAMASCO'    => ['DAM'],
        'CORAL'      => ['COR'],
        'NUDE'       => ['NUD'],
        'BEIGE'      => ['BEI'],
        'VERDE'      => ['VER'],
        'PETROLEO'   => ['PET'],
        'NARANJA'    => ['NAR'],
        'AMARILLO'   => ['AMA'],
        'CAFÉ'       => ['CAF'],
        'CAFE'       => ['CAF'],
        'CEREZA'     => ['CER'],
        'VINO'       => ['VIN'],
        'ESTAMPADO'  => ['EST', 'PRI'],
        'PIEL'       => ['PIE', 'NUD'],
        'JEANS'      => ['JEA', 'AZU'],
        'NIÑO'       => ['NIN', 'AZU'],
        'NIÑA'       => ['NIN', 'ROS'],
    ];

    $allKnownColorCodes = [];
    foreach ($colorMap as $codes) {
        foreach ($codes as $c) {
            $allKnownColorCodes[$c] = true;
        }
    }
    $allKnownColorCodes = array_keys($allKnownColorCodes);

    /**
     * Parsea la columna de Color/Talla de la web de Lady Genny.
     */
    function parseOutOfStockDetails(string $detailsStr, array $colorMap): array {
        $trimmed = trim($detailsStr);
        if ($trimmed === '' || strcasecmp($trimmed, 'Todos') === 0) {
            return ['all' => true, 'rules' => []];
        }

        // Reemplazar tallas fraccionarias (ej: "0/3M" -> "0-3M", "6 / 8" -> "6-8")
        $normalized = preg_replace('/(\d+)\s*\/\s*(\d+)/', '$1-$2', $trimmed);
        $parts = explode('/', $normalized);
        $rules = [];

        foreach ($parts as $part) {
            $cleanPart = trim(strtoupper($part));
            if ($cleanPart === '') continue;

            $matchedColorCodes = [];
            $partWithoutColor = $cleanPart;

            foreach ($colorMap as $colorName => $codes) {
                if (preg_match('/\b' . preg_quote($colorName, '/') . '\b/u', $cleanPart)) {
                    $matchedColorCodes = array_merge($matchedColorCodes, $codes);
                    $partWithoutColor = trim(preg_replace('/\b' . preg_quote($colorName, '/') . '\b/u', '', $partWithoutColor));
                }
            }

            $sizeStr = trim($partWithoutColor);

            $rules[] = [
                'raw'         => $cleanPart,
                'color_codes' => array_unique($matchedColorCodes),
                'size'        => $sizeStr,
            ];
        }

        return ['all' => false, 'rules' => $rules];
    }

    /**
     * Evalúa si una variante específica está agotada según las reglas de su modelo.
     */
    function isVariantOutOfStock(string $sellerSku, string $model, array $parsedRule, array $allKnownColorCodes): bool {
        if ($parsedRule['all']) {
            return true;
        }

        $cleanSku = strtoupper(trim($sellerSku));
        if (str_starts_with($cleanSku, 'L-')) $cleanSku = substr($cleanSku, 2);
        if (str_starts_with($cleanSku, 'RIP-')) $cleanSku = substr($cleanSku, 4);

        $cleanModel = strtoupper(trim($model));
        if (str_starts_with($cleanModel, 'L-')) $cleanModel = substr($cleanModel, 2);

        $suffix = $cleanSku;
        if (str_starts_with($suffix, $cleanModel)) {
            $suffix = ltrim(substr($suffix, strlen($cleanModel)), '-');
        }

        $tokens = explode('-', $suffix);

        // Verificar si el SKU contiene algún código de color conocido
        $skuHasAnyColor = false;
        foreach ($allKnownColorCodes as $kc) {
            if (in_array($kc, $tokens, true)) {
                $skuHasAnyColor = true;
                break;
            }
        }

        foreach ($parsedRule['rules'] as $rule) {
            $colorMatch = true;
            $sizeMatch = true;

            // 1. Verificación de color
            if (!empty($rule['color_codes'])) {
                if ($skuHasAnyColor) {
                    $colorFound = false;
                    foreach ($rule['color_codes'] as $code) {
                        if (in_array($code, $tokens, true)) {
                            $colorFound = true;
                            break;
                        }
                    }
                    $colorMatch = $colorFound;
                } else {
                    // Producto mono-color sin código de color explícito en SKU
                    $colorMatch = true;
                }
            }

            // 2. Verificación de talla
            if ($rule['size'] !== '') {
                $targetSize = $rule['size'];
                if ($targetSize === 'TALLA UNICA' || $targetSize === 'UNICA') {
                    $sizeMatch = in_array('U', $tokens, true) || in_array('TU', $tokens, true) || in_array('UNICA', $tokens, true) || empty($suffix);
                } else {
                    if (str_contains($targetSize, '-')) {
                        $sizeMatch = str_contains($suffix, $targetSize);
                    } else {
                        $sizeMatch = in_array($targetSize, $tokens, true);
                    }
                }
            }

            if ($colorMatch && $sizeMatch) {
                return true;
            }
        }

        return false;
    }

    // Cache de reglas parseadas por modelo
    $parsedRulesCache = [];

    // 4. Si es consulta de un solo modelo (test individual)
    if ($singleModelCheck !== '') {
        $checkNorm = strtoupper($singleModelCheck);
        $cleanCheck = $checkNorm;
        if (str_starts_with($cleanCheck, 'L-')) $cleanCheck = substr($cleanCheck, 2);
        if (str_starts_with($cleanCheck, 'RIP-')) $cleanCheck = substr($cleanCheck, 4);

        $matchedModel = null;
        if (isset($outOfStockModels[$cleanCheck])) {
            $matchedModel = $cleanCheck;
        } else {
            // Probar extrayendo el modelo padre si se pasó un SKU variante
            $tokens = explode('-', $cleanCheck);
            for ($len = count($tokens); $len >= 1; $len--) {
                $cand = implode('-', array_slice($tokens, 0, $len));
                if (isset($outOfStockModels[$cand])) {
                    $matchedModel = $cand;
                    break;
                }
            }
        }

        $isAgotado = false;
        $ruleDetails = null;
        if ($matchedModel !== null) {
            $rule = parseOutOfStockDetails($outOfStockModels[$matchedModel]['details'] ?? '', $colorMap);
            $isAgotado = isVariantOutOfStock($checkNorm, $matchedModel, $rule, $allKnownColorCodes);
            $ruleDetails = $outOfStockModels[$matchedModel]['details'] ?? '';
        }

        echo json_encode([
            'success'               => true,
            'mode'                  => 'single_model_check',
            'query_model'           => $singleModelCheck,
            'matched_web_model'     => $matchedModel,
            'is_out_of_stock'       => $isAgotado,
            'applied_stock'         => $isAgotado ? 0 : 15,
            'status_label'          => $isAgotado ? 'AGOTADO (Stock 0)' : 'DISPONIBLE (Stock 15)',
            'ladygenny_details'     => $matchedModel ? ($outOfStockModels[$matchedModel] ?? null) : null,
            'total_web_out_of_stock'=> $totalAgotadosWeb,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 5. Cruzar contra productos Lady Genny en BD local
    $db = Database::getInstance();

    // Obtener IDs de las tiendas seleccionadas
    $storeNames = array_column($targetAccounts, 'name');
    $storePlaceholders = implode(',', array_fill(0, count($storeNames), '?'));
    $dbStores = $db->fetchAll("SELECT id, name FROM stores WHERE name IN ($storePlaceholders)", $storeNames);
    $storeIdByName = array_column($dbStores, 'id', 'name');

    // Consultar todos los productos de la marca Lady Genny con su inventario
    $sqlLadyGenny = <<<SQL
        SELECT 
            si.id AS inventory_id,
            si.store_id,
            st.name AS store_name,
            si.seller_sku,
            si.stock AS current_stock,
            p.id AS product_id,
            p.parent_sku,
            p.model,
            p.title,
            p.brand
        FROM store_inventory si
        JOIN stores st ON si.store_id = st.id
        JOIN products p ON si.product_id = p.id
        WHERE p.brand LIKE '%LADY GENNY%'
          AND st.name IN ($storePlaceholders)
SQL;

    $ladyGennyItems = $db->fetchAll($sqlLadyGenny, $storeNames);
    $totalLadyGennyVariants = count($ladyGennyItems);

    $itemsToUpdateByStore = [];
    $countToZero = 0;
    $countToFifteen = 0;
    $sampleZero = [];
    $sampleFifteen = [];

    foreach ($ladyGennyItems as $item) {
        $sName = $item['store_name'];
        $rawModel = strtoupper(trim((string) ($item['model'] ?: $item['parent_sku'])));
        $sku      = strtoupper(trim((string) $item['seller_sku']));

        $cleanModel = $rawModel;
        if (str_starts_with($cleanModel, 'L-')) $cleanModel = substr($cleanModel, 2);
        if (str_starts_with($cleanModel, 'RIP-')) $cleanModel = substr($cleanModel, 4);

        $isAgotado = false;
        $matchedRuleDetails = null;

        // 1. Coincidencia directa por modelo
        if (isset($outOfStockModels[$cleanModel])) {
            if (!isset($parsedRulesCache[$cleanModel])) {
                $parsedRulesCache[$cleanModel] = parseOutOfStockDetails($outOfStockModels[$cleanModel]['details'] ?? '', $colorMap);
            }
            $rule = $parsedRulesCache[$cleanModel];
            $isAgotado = isVariantOutOfStock($sku, $cleanModel, $rule, $allKnownColorCodes);
            $matchedRuleDetails = $outOfStockModels[$cleanModel]['details'] ?? '';
        } else {
            // 2. Coincidencia por prefijos del SKU (ej. para variantes donde el modelo esté en los tokens)
            $tokens = explode('-', $sku);
            for ($len = count($tokens); $len >= 1; $len--) {
                $cand = implode('-', array_slice($tokens, 0, $len));
                if (str_starts_with($cand, 'L-')) $cand = substr($cand, 2);
                if (str_starts_with($cand, 'RIP-')) $cand = substr($cand, 4);
                if (isset($outOfStockModels[$cand])) {
                    if (!isset($parsedRulesCache[$cand])) {
                        $parsedRulesCache[$cand] = parseOutOfStockDetails($outOfStockModels[$cand]['details'] ?? '', $colorMap);
                    }
                    $rule = $parsedRulesCache[$cand];
                    $isAgotado = isVariantOutOfStock($sku, $cand, $rule, $allKnownColorCodes);
                    $matchedRuleDetails = $outOfStockModels[$cand]['details'] ?? '';
                    break;
                }
            }
        }

        $targetStock = $isAgotado ? 0 : 15;

        if ($targetStock === 0) {
            $countToZero++;
            if (count($sampleZero) < 15) {
                $detLabel = $matchedRuleDetails ? " · Web: {$matchedRuleDetails}" : '';
                $sampleZero[] = "{$item['seller_sku']} (Modelo: {$cleanModel}{$detLabel})";
            }
        } else {
            $countToFifteen++;
            if (count($sampleFifteen) < 15 && $matchedRuleDetails !== null) {
                // Variante disponible de un modelo que tiene agotados parciales
                $sampleFifteen[] = "{$item['seller_sku']} (Modelo: {$cleanModel} · Disponible, Web agotó: {$matchedRuleDetails})";
            } elseif (count($sampleFifteen) < 15 && count($ladyGennyItems) - $countToFifteen < 30) {
                $sampleFifteen[] = "{$item['seller_sku']} (Modelo: {$cleanModel} · Disponible)";
            }
        }

        $itemsToUpdateByStore[$sName][] = [
            'inventory_id' => (int) $item['inventory_id'],
            'seller_sku'   => $item['seller_sku'],
            'target_stock' => $targetStock,
        ];
    }

    // 6. Si es dry_run (simulación previa), devolver resultados sin modificar BD ni API
    if ($isDryRun) {
        $durationMs = (int) round((microtime(true) - $startTime) * 1000);
        echo json_encode([
            'success'                => true,
            'dry_run'                => true,
            'message'                => 'Simulación de sincronización Lady Genny completada con discriminación por Color y Talla (sin cambios en BD ni API).',
            'scraped_out_of_stock'   => $totalAgotadosWeb,
            'total_variants_matched' => $totalLadyGennyVariants,
            'will_set_to_0_stock'    => $countToZero,
            'will_set_to_15_stock'   => $countToFifteen,
            'sample_out_of_stock'    => $sampleZero,
            'sample_available_15'    => $sampleFifteen,
            'duration_ms'            => $durationMs,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 7. Aplicar actualización en MySQL y enviar Feeds a Falabella
    $feedService = new FalabellaFeedService();
    $storeResults = [];
    $sqlUpdate = 'UPDATE store_inventory SET stock = :stock, last_synced_at = NOW() WHERE id = :id';
    $sqlMirrorUpdate = 'UPDATE store_inventory SET stock = :stock, last_synced_at = NOW() WHERE store_id = :store_id AND seller_sku = :mirror_sku';

    foreach ($targetAccounts as $account) {
        $sName = $account['name'];
        $storeId = (int) ($storeIdByName[$sName] ?? 0);
        $items = $itemsToUpdateByStore[$sName] ?? [];

        // Obtener mapa de todos los seller_sku reales existentes en esta tienda
        $existingRows = $db->fetchAll(
            'SELECT seller_sku FROM store_inventory WHERE store_id = :store_id',
            [':store_id' => $storeId]
        );
        $existingStoreSkus = [];
        foreach ($existingRows as $er) {
            $existingStoreSkus[strtoupper(trim($er['seller_sku']))] = $er['seller_sku'];
        }

        $feedItemsMap = [];
        foreach ($items as $it) {
            $db->query($sqlUpdate, [
                ':stock' => $it['target_stock'],
                ':id'    => $it['inventory_id'],
            ]);

            $sku = (string) $it['seller_sku'];
            $stockQty = (int) $it['target_stock'];

            $mirrorSku = str_starts_with($sku, 'L-') ? substr($sku, 2) : ('L-' . $sku);
            $mirrorNorm = strtoupper(trim($mirrorSku));

            // Sincronizar y despachar la variante espejo SOLO SI EXISTE en esta tienda
            if ($mirrorSku !== '' && isset($existingStoreSkus[$mirrorNorm])) {
                $actualMirrorSku = $existingStoreSkus[$mirrorNorm];
                $db->query($sqlMirrorUpdate, [
                    ':stock'      => $stockQty,
                    ':store_id'   => $storeId,
                    ':mirror_sku' => $actualMirrorSku,
                ]);

                $feedItemsMap[$actualMirrorSku] = $stockQty;
            }

            // El SKU original siempre existe en la tienda
            $feedItemsMap[$sku] = $stockQty;
        }

        $feedItems = [];
        foreach ($feedItemsMap as $fSku => $fQty) {
            $feedItems[] = [
                'seller_sku' => $fSku,
                'quantity'   => $fQty,
            ];
        }

        $feedResult = [
            'total_items'  => 0,
            'batches_sent' => 0,
            'feed_ids'     => [],
            'errors'       => [],
        ];

        if (!empty($feedItems)) {
            $feedResult = $feedService->dispatchBatchedStockFeed($account, $feedItems, 1000, $storeId);
        }

        $storeResults[] = [
            'store'            => $sName,
            'variants_updated' => count($items),
            'batches_sent'     => $feedResult['batches_sent'],
            'feed_ids'         => $feedResult['feed_ids'],
            'feed_errors'      => $feedResult['errors'],
        ];
    }

    $durationMs = (int) round((microtime(true) - $startTime) * 1000);

    echo json_encode([
        'success'                => true,
        'dry_run'                => false,
        'scraped_out_of_stock'   => $totalAgotadosWeb,
        'total_variants_updated' => $totalLadyGennyVariants,
        'set_to_0_stock'         => $countToZero,
        'set_to_15_stock'        => $countToFifteen,
        'sample_out_of_stock'    => $sampleZero,
        'sample_available_15'    => $sampleFifteen,
        'stores_updated'         => $storeResults,
        'duration_ms'            => $durationMs,
        'message'                => "Sincronización Lady Genny completada. Se actualizaron {$totalLadyGennyVariants} variantes y se enviaron los feeds de stock a Falabella.",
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
