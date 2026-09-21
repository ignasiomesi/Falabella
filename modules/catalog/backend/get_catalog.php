<?php

declare(strict_types=1);

/**
 * get_catalog.php — Catálogo unificado en JSON por SKU Padre y Variantes colapsables.
 *
 * Retorna todos los productos agrupados por Modelo / SKU Padre maestro,
 * conteniendo adentro cada variante (talla, color, seller_sku) con el stock
 * y precio desglosado por tienda y enlace directo a Falabella.
 */

require_once dirname(__DIR__, 3) . '/config/config.php';
require_once dirname(__DIR__, 3) . '/src/Database.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

// Solo GET permitido para lectura
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Método no permitido. Usar GET.']);
    exit;
}

ini_set('memory_limit', '512M');

// ── Parámetros de filtro ──────────────────────────────────────────────────────

$search    = trim((string) ($_GET['q'] ?? $_GET['search'] ?? ''));
$storeName = trim((string) ($_GET['store']  ?? ''));
$status    = trim((string) ($_GET['status'] ?? ''));

// Whitelist de estados válidos
$validStatuses = ['active', 'inactive', 'deleted', 'other'];
if ($status !== '' && !in_array($status, $validStatuses, true)) {
    $status = '';
}

// ── Construir consulta SQL dinámica ──────────────────────────────────────────

try {
    $db = Database::getInstance();

    // Base: productos con al menos un registro de inventario
    $sql = <<<SQL
        SELECT
            p.id           AS product_id,
            p.parent_sku,
            p.model,
            p.title,
            p.image_url,
            p.brand,
            p.category,
            s.id           AS store_id,
            s.name         AS store_name,
            si.seller_sku,
            si.shop_sku,
            si.falabella_url,
            si.stock,
            si.regular_price,
            si.sale_price,
            si.status,
            si.content_score,
            si.qc_status,
            si.last_synced_at
        FROM products p
        INNER JOIN store_inventory si ON si.product_id = p.id
        INNER JOIN stores s           ON s.id = si.store_id
        WHERE s.is_active = 1
    SQL;

    $params = [];

    // Filtro de búsqueda libre (título, sku padre, modelo o sku vendedor variante)
    if ($search !== '') {
        $sql .= ' AND (p.title LIKE :s1 OR p.parent_sku LIKE :s2 OR p.model LIKE :s3 OR si.seller_sku LIKE :s4)';
        $params[':s1'] = '%' . $search . '%';
        $params[':s2'] = '%' . $search . '%';
        $params[':s3'] = '%' . $search . '%';
        $params[':s4'] = '%' . $search . '%';
    }

    // Filtro por tienda
    if ($storeName !== '') {
        $sql .= ' AND LOWER(s.name) = LOWER(:store_name)';
        $params[':store_name'] = $storeName;
    }

    // Filtro por estado (permite ver la ficha completa del producto si tiene variantes en dicho estado)
    if ($status !== '') {
        if ($status === 'deleted') {
            $sql .= " AND p.id IN (SELECT DISTINCT product_id FROM store_inventory WHERE status = 'deleted' OR seller_sku LIKE '%_DELETED_%')";
        } elseif ($status === 'other') {
            $sql .= " AND p.id IN (SELECT DISTINCT product_id FROM store_inventory WHERE status NOT IN ('active', 'inactive', 'deleted'))";
        } else {
            $sql .= " AND p.id IN (SELECT DISTINCT product_id FROM store_inventory WHERE status = :status AND seller_sku NOT LIKE '%_DELETED_%')";
            $params[':status'] = $status;
        }
    }

    // Orden inicial: por SKU Padre maestro alfabéticamente, luego variante y tienda
    $sql .= ' ORDER BY COALESCE(NULLIF(p.model, ""), p.parent_sku) ASC, si.seller_sku ASC, s.name ASC';

    $rows = $db->fetchAll($sql, $params);

    // ── Agrupar por Producto Padre Maestro y Variantes ──────────────────────────

    $catalog      = [];
    $productMap   = []; // [product_id => index en $catalog]
    $statusCounts = [
        'active'   => 0,
        'inactive' => 0,
        'deleted'  => 0,
        'other'    => 0,
    ];

    $totalVariantsCount = 0;
    $totalStockCount    = 0;

    foreach ($rows as $row) {
        $prodId    = (int) $row['product_id'];
        $sku       = $row['parent_sku'];
        $sellerSku = $row['seller_sku'];
        $stock     = (int) $row['stock'];
        $regPrice  = $row['regular_price'] !== null ? (float) $row['regular_price'] : null;
        $salePrice = $row['sale_price']    !== null ? (float) $row['sale_price']    : null;
        $effPrice  = ($salePrice !== null && $salePrice > 0) ? $salePrice : $regPrice;

        $isDeleted = (stripos($sku, '_DELETED_') !== false) 
                  || (stripos($sellerSku, '_DELETED_') !== false) 
                  || ($row['status'] === 'deleted');

        $effectiveStatus = $isDeleted ? 'deleted' : $row['status'];

        if (!isset($productMap[$prodId])) {
            $productMap[$prodId] = count($catalog);
            $catalog[] = [
                'product_id'      => $prodId,
                'parent_sku'      => $sku,
                'model'           => $row['model'] ?: $sku,
                'title'           => $row['title'],
                'image_url'       => $row['image_url'],
                'brand'           => $row['brand'],
                'category'        => $row['category'],
                'is_deleted'      => $isDeleted,
                'total_stock'     => 0,
                'min_price'       => null,
                'max_price'       => null,
                'variant_count'   => 0,
                'stores_summary'  => [],
                'variants_map'    => [],
                'variants'        => [],
            ];
        }

        $pIdx = $productMap[$prodId];
        $parent = &$catalog[$pIdx];

        // Tienda en el resumen del padre
        if (!in_array($row['store_name'], $parent['stores_summary'], true)) {
            $parent['stores_summary'][] = $row['store_name'];
        }

        // Acumular stock total
        $parent['total_stock'] += $stock;
        $totalStockCount += $stock;

        // Rango de precios del padre
        if ($effPrice !== null && $effPrice > 0) {
            if ($parent['min_price'] === null || $effPrice < $parent['min_price']) {
                $parent['min_price'] = $effPrice;
            }
            if ($parent['max_price'] === null || $effPrice > $parent['max_price']) {
                $parent['max_price'] = $effPrice;
            }
        }

        // Agrupar variantes por seller_sku
        if (!isset($parent['variants_map'][$sellerSku])) {
            $parent['variants_map'][$sellerSku] = count($parent['variants']);
            $totalVariantsCount++;

            // URL para la variante en Falabella
            $searchUrl = !empty($row['falabella_url']) 
                ? $row['falabella_url'] 
                : 'https://www.falabella.com/falabella-cl/search?Ntt=' . rawurlencode($row['title']);

            $parent['variants'][] = [
                'seller_sku'          => $sellerSku,
                'url'                 => $searchUrl,
                'falabella_url'       => $searchUrl,
                'falabella_search_url'=> $searchUrl,
                'total_stock'         => 0,
                'min_price'           => null,
                'max_price'           => null,
                'status'              => $effectiveStatus,
                'stores'              => [],
            ];
        }

        $vIdx = $parent['variants_map'][$sellerSku];
        $variant = &$parent['variants'][$vIdx];

        $variant['total_stock'] += $stock;

        if ($variant['status'] !== 'active' && $effectiveStatus === 'active') {
            $variant['status'] = 'active';
        }

        if ($effPrice !== null && $effPrice > 0) {
            if ($variant['min_price'] === null || $effPrice < $variant['min_price']) {
                $variant['min_price'] = $effPrice;
            }
            if ($variant['max_price'] === null || $effPrice > $variant['max_price']) {
                $variant['max_price'] = $effPrice;
            }
        }

        // Determinar nombre del seller para Falabella
        $sellerName = match(strtolower($row['store_name'])) {
            'crazyfamily'        => 'CrazyFamily',
            'ofertasimperdibles' => 'OfertasImperdibles',
            'abizi'              => 'Comercializadora Abizi',
            default              => $row['store_name'],
        };

        if (!empty($row['falabella_url'])) {
            $directStoreUrl = $row['falabella_url'];
        } elseif (!empty($row['shop_sku'])) {
            $directStoreUrl = 'https://www.falabella.com/falabella-cl/product/' . rawurlencode($row['shop_sku']);
        } else {
            $directStoreUrl = 'https://www.falabella.com/falabella-cl/search?Ntt=' . rawurlencode($row['title']) . '&f.product.sellerName=' . rawurlencode($sellerName);
        }

        // Si la variante aún no tiene URL directa y esta tienda la tiene, adoptarla
        if (!empty($row['falabella_url'])) {
            $variant['falabella_search_url'] = $row['falabella_url'];
            $variant['falabella_url']        = $row['falabella_url'];
            $variant['url']                  = $row['falabella_url'];
        }

        $variant['stores'][] = [
            'store_id'            => (int) $row['store_id'],
            'store_name'          => $row['store_name'],
            'shop_sku'            => $row['shop_sku'],
            'stock'               => $stock,
            'regular_price'       => $regPrice,
            'sale_price'          => $salePrice,
            'effective_price'     => $effPrice,
            'status'              => $effectiveStatus,
            'content_score'       => $row['content_score'] !== null ? (int) $row['content_score'] : null,
            'qc_status'           => $row['qc_status'] ?: null,
            'url'                 => $directStoreUrl,
            'falabella_url'       => $directStoreUrl,
            'falabella_search_url'=> $directStoreUrl,
            'last_synced_at'      => $row['last_synced_at'],
        ];

        // Adoptar la primera URL real en el producto padre
        if (empty($parent['url']) && !empty($directStoreUrl)) {
            $parent['url'] = $directStoreUrl;
        }

        unset($variant, $parent);
    }

    // Limpieza de campos temporales y cómputo de métricas finales por padre
    foreach ($catalog as &$p) {
        unset($p['variants_map']);
        $p['variant_count'] = count($p['variants']);

        $activeCount   = 0;
        $inactiveCount = 0;
        $deletedCount  = 0;
        $otherCount    = 0;

        foreach ($p['variants'] as &$v) {
            $hasActive   = false;
            $hasInactive = false;
            $hasDeleted  = (stripos($v['seller_sku'], '_DELETED_') !== false);
            $hasOther    = false;

            foreach ($v['stores'] as $st) {
                $stStatus = strtolower($st['status'] ?? '');
                if ($stStatus === 'active') {
                    $hasActive = true;
                } elseif ($stStatus === 'inactive') {
                    $hasInactive = true;
                } elseif ($stStatus === 'deleted' || stripos($st['seller_sku'] ?? '', '_DELETED_') !== false) {
                    $hasDeleted = true;
                } else {
                    $hasOther = true;
                }
            }

            if ($hasActive)   $activeCount++;
            if ($hasInactive) $inactiveCount++;
            if ($hasDeleted)  $deletedCount++;
            if ($hasOther)    $otherCount++;

            $v['has_active']   = $hasActive;
            $v['has_inactive'] = $hasInactive;
            $v['has_deleted']  = $hasDeleted;
            $v['has_other']    = $hasOther;
            $v['is_mixed']     = ($hasDeleted && ($hasActive || $hasInactive));

            if ($v['is_mixed']) {
                $v['status'] = 'mixed';
            } elseif ($hasActive) {
                $v['status'] = 'active';
            } elseif ($hasInactive) {
                $v['status'] = 'inactive';
            } elseif ($hasDeleted) {
                $v['status'] = 'deleted';
            } else {
                $v['status'] = 'other';
            }
        }
        unset($v);

        $p['active_count']   = $activeCount;
        $p['inactive_count'] = $inactiveCount;
        $p['deleted_count']  = $deletedCount;
        $p['other_count']    = $otherCount;

        $p['has_active']     = ($activeCount > 0);
        $p['has_inactive']   = ($inactiveCount > 0);
        $p['has_deleted']    = ($deletedCount > 0 || $p['is_deleted']);
        $p['is_all_deleted'] = ($p['is_deleted'] || ($p['variant_count'] > 0 && $deletedCount === $p['variant_count'] && $activeCount === 0 && $inactiveCount === 0));

        // Conteo global de modelos según los estados que contienen sus variantes
        if ($p['has_active']) {
            $statusCounts['active']++;
        }
        if ($p['has_inactive']) {
            $statusCounts['inactive']++;
        }
        if ($p['has_deleted']) {
            $statusCounts['deleted']++;
        }
        if ($otherCount > 0) {
            $statusCounts['other']++;
        }
    }
    unset($p);

    // ── Fecha de última sincronización ────────────────────────────────────────

    $lastSync = $db->fetchOne(
        "SELECT MAX(created_at) AS last_at FROM sync_logs WHERE status = 'success'"
    );
    $lastSyncedAt = $lastSync['last_at'] ?? null;
    if (!$lastSyncedAt) {
        $maxInv = $db->fetchOne("SELECT MAX(last_synced_at) AS last_at FROM store_inventory");
        $lastSyncedAt = $maxInv['last_at'] ?? null;
    }

    http_response_code(200);
    echo json_encode([
        'success'        => true,
        'total_models'   => count($catalog),
        'total_variants' => $totalVariantsCount,
        'total_stock'    => $totalStockCount,
        'status_counts'  => $statusCounts,
        'last_synced_at' => $lastSyncedAt,
        'catalog'        => $catalog,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

} catch (Throwable $e) {
    error_log('[get_catalog] Error: ' . $e->getMessage());

    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Error interno al obtener el catálogo: ' . $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}
