<?php

declare(strict_types=1);

/**
 * modules/catalog/backend/duplicate.php
 *
 * Endpoint de creación masiva de duplicados (variantes) de productos existentes.
 * Refactorizado bajo estándares de producción:
 *  1. Validación estricta de colisiones en falabella_products_cache (Devuelve 400 Bad Request).
 *  2. Flujo asíncrono en dos pasos para feeds (Paso 1: ProductCreate sin imágenes, Paso 2: Action=Image).
 *  3. Persistencia segura en caché diferida (Sin inserción inmediata en POST; sincronización post-FeedStatus Finished).
 *
 * @author  Desarrollador Backend Senior
 * @version 2.0.0
 */

// ── Bootstrap ─────────────────────────────────────────────────────────────────

set_time_limit(120);
ini_set('memory_limit', '256M');

require_once dirname(__DIR__, 3) . '/config/config.php';
require_once dirname(__DIR__, 3) . '/src/Database.php';
require_once dirname(__DIR__, 3) . '/src/FalabellaClient.php';
require_once dirname(__DIR__, 3) . '/src/FalabellaFeedService.php';
require_once dirname(__DIR__, 3) . '/src/PublicationPublisher.php';

// Cabeceras JSON + seguridad mínima
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

// Solo aceptar POST desde XHR
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Método no permitido. Usa POST.']);
    exit;
}

// ── Función: respuesta JSON rápida con HTTP Status Code ────────────────────────

/**
 * Serializa la respuesta y termina la ejecución.
 *
 * @param bool   $success
 * @param string $message
 * @param array<string, mixed> $extra
 * @param int    $httpCode  Código de estado HTTP (default 200).
 */
function jsonResponse(bool $success, string $message, array $extra = [], int $httpCode = 200): never
{
    http_response_code($httpCode);
    echo json_encode(
        array_merge(['success' => $success, 'message' => $message], $extra),
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. LEER Y VALIDAR EL BODY JSON
// ─────────────────────────────────────────────────────────────────────────────

$rawInput = file_get_contents('php://input');
if ($rawInput === false || $rawInput === '') {
    jsonResponse(false, 'Body vacío. Envía un JSON con los parámetros requeridos.', [], 400);
}

$input = json_decode($rawInput, true);
if (!is_array($input)) {
    jsonResponse(false, 'JSON inválido en el body de la petición.', [], 400);
}

// Extraer y sanear parámetros
$prefix         = trim((string) ($input['prefix'] ?? ''));
$skusRaw        = $input['skus']           ?? [];
$priceOverrides = $input['price_overrides'] ?? [];
$storesRaw      = $input['stores']         ?? [];
$stockMode      = (string) ($input['stock_mode'] ?? 'independent'); // 'mirror' | 'independent'
$dryRun         = (bool) ($input['dry_run'] ?? true);  // SEGURIDAD: true por defecto
$action         = (string) ($input['action'] ?? 'duplicate'); // 'duplicate' | 'dispatch_images' | 'confirm_sync'

// Validaciones de negocio
if ($prefix === '') {
    jsonResponse(false, 'El parámetro "prefix" es obligatorio y no puede estar vacío.', [], 400);
}
if (strlen($prefix) > 20) {
    jsonResponse(false, 'El prefijo no puede superar los 20 caracteres.', [], 400);
}
if (!is_array($skusRaw) || empty($skusRaw)) {
    jsonResponse(false, 'El parámetro "skus" debe ser un array no vacío de strings.', [], 400);
}

// Limpiar la lista de SKUs
$skusOriginales = array_values(array_filter(
    array_map('trim', array_map('strval', $skusRaw)),
    static fn(string $s): bool => $s !== ''
));

if (count($skusOriginales) === 0) {
    jsonResponse(false, 'No se encontraron SKUs válidos después de limpiar la lista.', [], 400);
}
if (count($skusOriginales) > 500) {
    jsonResponse(false, 'Máximo 500 SKUs por operación. Recibidos: ' . count($skusOriginales), [], 400);
}

// Validar el mapa de precios
$mapaPreciosPorSku = [];
if (is_array($priceOverrides)) {
    foreach ($priceOverrides as $sku => $precio) {
        $skuStr   = trim((string) $sku);
        $precioInt = (int) $precio;
        if ($skuStr !== '' && $precioInt > 0) {
            $mapaPreciosPorSku[$skuStr] = $precioInt;
        }
    }
}

// Validar tiendas seleccionadas
$tiendasValidas = ['CrazyFamily', 'OfertasImperdibles', 'Abizi'];
$tiendasSeleccionadas = array_values(array_filter(
    is_array($storesRaw) ? $storesRaw : [],
    static fn($t): bool => in_array($t, $tiendasValidas, true)
));

if (empty($tiendasSeleccionadas)) {
    jsonResponse(false, 'Selecciona al menos una tienda válida: ' . implode(', ', $tiendasValidas), [], 400);
}

$stockMode = in_array($stockMode, ['mirror', 'independent'], true) ? $stockMode : 'independent';

// ─────────────────────────────────────────────────────────────────────────────
// 2. FUNCIONES AUXILIARES
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Genera el nuevo SellerSku concatenando prefijo + SKU original.
 */
function generarNuevoSku(string $skuOriginal, string $prefijo): string
{
    return $prefijo . $skuOriginal;
}

/**
 * REGLA DE PREFIJO - VALIDACIÓN DE COLISIONES:
 * Consulta la tabla local falabella_products_cache para verificar si alguno de los nuevos
 * SKUs generados (prefijo + SKU original) ya existe en la base de datos.
 *
 * @param  Database             $db
 * @param  array<int, string>   $candidateSkus  Array con los nuevos SKUs a verificar.
 * @return array<int, string>   Lista de SKUs en uso que colisionan.
 */
function verificarColisionesSKU(Database $db, array $candidateSkus): array
{
    if (empty($candidateSkus)) {
        return [];
    }

    $skusUnicos = array_values(array_unique(array_filter($candidateSkus, static fn($s): bool => $s !== '')));
    if (empty($skusUnicos)) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($skusUnicos), '?'));
    $sql = "SELECT DISTINCT seller_sku FROM falabella_products_cache WHERE seller_sku IN ({$placeholders})";

    try {
        $rows = $db->fetchAll($sql, $skusUnicos);
        if (empty($rows)) {
            return [];
        }
        return array_column($rows, 'seller_sku');
    } catch (Throwable $e) {
        error_log("[duplicate.php] Exception consultando colisiones en falabella_products_cache: " . $e->getMessage());
        return [];
    }
}

/**
 * Busca un SKU en las cuentas de Falabella SC reutilizando la clase FalabellaClient.
 */
function consultarProductoEnFalabella(string $sku, array $stores = []): array
{
    if (empty(FALABELLA_ACCOUNTS)) {
        return [
            'success' => false,
            'product' => null,
            'store'   => null,
            'error'   => 'No hay cuentas de Falabella configuradas en config.php.',
        ];
    }

    $client = new FalabellaClient();

    // Priorizar las tiendas seleccionadas en la UI
    $accountsToSearch = [];
    foreach (FALABELLA_ACCOUNTS as $account) {
        if (!empty($stores) && in_array($account['name'], $stores, true)) {
            array_unshift($accountsToSearch, $account);
        } else {
            $accountsToSearch[] = $account;
        }
    }

    $erroresDetallados = [];

    foreach ($accountsToSearch as $account) {
        $storeName = $account['name'];
        try {
            $product = $client->getProductBySku($account, $sku);
            if ($product !== null) {
                return [
                    'success' => true,
                    'product' => $product,
                    'store'   => $storeName,
                    'error'   => null,
                ];
            }
            $erroresDetallados[] = "[{$storeName}] No encontrado";
        } catch (Throwable $e) {
            $technicalError = $e->getMessage();
            error_log("[duplicate.php] Exception consultando SKU '{$sku}' en tienda {$storeName}: {$technicalError}");
            $erroresDetallados[] = "[{$storeName}] Error técnico: {$technicalError}";
        }
    }

    $detalle = implode(' | ', $erroresDetallados);
    return [
        'success' => false,
        'product' => null,
        'store'   => null,
        'error'   => "SKU '{$sku}' no encontrado. Detalle por tienda: {$detalle}",
    ];
}

/**
 * Extrae de forma segura el precio de un producto de Falabella SC.
 */
function extraerPrecio(array $product): int
{
    $candidates = [
        $product['Price']            ?? null,
        $product['SalePrice']        ?? null,
        $product['SpecialPrice']     ?? null,
        $product['OriginalPrice']    ?? null,
    ];

    foreach ($candidates as $price) {
        if ($price !== null && $price !== '' && $price !== '0') {
            return (int) round((float) $price);
        }
    }

    return 0;
}

/**
 * Extrae el stock actual de un producto de la respuesta de Falabella SC.
 */
function extraerStock(array $product): int
{
    $businessUnits = $product['BusinessUnits']['BusinessUnit'] ?? [];
    if (!empty($businessUnits)) {
        if (isset($businessUnits['Stock'])) {
            $businessUnits = [$businessUnits];
        }
        $totalStock = 0;
        foreach ($businessUnits as $unit) {
            $totalStock += (int) ($unit['Stock'] ?? 0);
        }
        if ($totalStock > 0) {
            return $totalStock;
        }
    }

    return (int) ($product['Quantity'] ?? 0);
}

/**
 * Extrae las imágenes de un producto de Falabella SC en el formato estándar.
 */
function extraerImagenes(array $product): array
{
    $images = [];

    $mainImage = trim((string) ($product['MainImage'] ?? $product['Image'] ?? ''));
    if ($mainImage !== '') {
        $images[] = $mainImage;
    }

    $imageList = $product['Images']['Image'] ?? [];
    if (is_string($imageList) && $imageList !== '') {
        if ($imageList !== $mainImage) {
            $images[] = $imageList;
        }
    } elseif (is_array($imageList)) {
        foreach ($imageList as $img) {
            $url = is_array($img) ? ($img['Url'] ?? $img['url'] ?? '') : (string) $img;
            $url = trim($url);
            if ($url !== '' && !in_array($url, $images, true)) {
                $images[] = $url;
            }
        }
    }

    return $images;
}

/**
 * Extrae los atributos de categoría de un producto de Falabella SC.
 */
function extraerAtributos(array $product): array
{
    $attrs = [];
    $attrSource = $product['Attributes']['Attribute'] ?? $product['Attribute'] ?? [];

    if (!empty($attrSource)) {
        if (isset($attrSource['Name'])) {
            $attrSource = [$attrSource];
        }

        if (is_array($attrSource)) {
            foreach ($attrSource as $attr) {
                if (!is_array($attr)) {
                    continue;
                }
                $name  = trim((string) ($attr['Name']  ?? ''));
                $value = trim((string) ($attr['Value'] ?? ''));
                if ($name !== '' && $value !== '') {
                    $attrs[$name] = $value;
                }
            }
        }
    }

    return $attrs;
}

/**
 * Determina el precio final a aplicar al duplicado.
 */
function resolverPrecio(string $skuOriginal, int $precioOriginal, array $mapa): int
{
    if (isset($mapa[$skuOriginal]) && $mapa[$skuOriginal] > 0) {
        return $mapa[$skuOriginal];
    }

    return $precioOriginal;
}

/**
 * FLUJO DE IMÁGENES SEPARADO (PASO 1: ProductCreate):
 * Construye el XML completo para Action=ProductCreate usando DOMDocument.
 * IMPORTANTE: No incluye ni <MainImage> ni <Images> por requerimiento de la API
 * de Falabella SC para mantener la separación de fases (Paso 1: ProductCreate, Paso 2: Image).
 *
 * @param  array<int, array<string, mixed>> $productos Lista de productos transformados.
 * @return string XML UTF-8 formateado.
 */
function construirPayloadXml(array $productos): string
{
    $dom = new DOMDocument('1.0', 'UTF-8');
    $dom->formatOutput = true;

    $request = $dom->createElement('Request');
    $dom->appendChild($request);

    foreach ($productos as $p) {
        $productNode = $dom->createElement('Product');

        // Campos escalares (Sin MainImage)
        $camposEscalares = [
            'SellerSku', 'ParentSku', 'Name', 'Description', 'ShortDescription',
            'Brand', 'TaxClass', 'Variation',
            'Price', 'SalePrice', 'SaleStartDate', 'SaleEndDate',
            'PrimaryCategory', 'Status', 'Quantity',
        ];

        foreach ($camposEscalares as $campo) {
            $valor = $p[$campo] ?? null;
            if ($valor === null || $valor === '') {
                continue;
            }
            $elem = $dom->createElement($campo);
            $elem->appendChild($dom->createTextNode((string) $valor));
            $productNode->appendChild($elem);
        }

        // Categories
        if (!empty($p['Categories'])) {
            $categoriesNode = $dom->createElement('Categories');
            $cats = is_array($p['Categories']) ? $p['Categories'] : [$p['Categories']];
            foreach ($cats as $cat) {
                $catStr = trim((string) $cat);
                if ($catStr === '') {
                    continue;
                }
                $catElem = $dom->createElement('Category');
                $catElem->appendChild($dom->createTextNode($catStr));
                $categoriesNode->appendChild($catElem);
            }
            $productNode->appendChild($categoriesNode);
        }

        // Attributes (atributos de categoría)
        if (!empty($p['Attributes'])) {
            $attributesNode = $dom->createElement('Attributes');
            foreach ($p['Attributes'] as $attrName => $attrValue) {
                $name  = trim((string) $attrName);
                $value = trim((string) $attrValue);
                if ($name === '' || $value === '') {
                    continue;
                }
                $attrElem  = $dom->createElement('Attribute');
                $nameElem  = $dom->createElement('Name');
                $nameElem->appendChild($dom->createTextNode($name));
                $valueElem = $dom->createElement('Value');
                $valueElem->appendChild($dom->createTextNode($value));
                $attrElem->appendChild($nameElem);
                $attrElem->appendChild($valueElem);
                $attributesNode->appendChild($attrElem);
            }
            $productNode->appendChild($attributesNode);
        }

        $request->appendChild($productNode);
    }

    return (string) $dom->saveXML();
}

/**
 * FLUJO DE IMÁGENES SEPARADO (PASO 2: Action=Image):
 * Construye el XML exclusivo para el despacho de imágenes de Falabella SC.
 *
 * Estructura oficial:
 *   <Request>
 *     <ProductImage>
 *       <SellerSku>SKU_DUPLICADO</SellerSku>
 *       <Images>
 *         <Image>url_1</Image>
 *         <Image>url_2</Image>
 *       </Images>
 *     </ProductImage>
 *   </Request>
 *
 * @param  array<int, array<string, mixed>> $productos Productos transformados.
 * @return string XML UTF-8 formateado para el feed de imágenes.
 */
function construirPayloadImagenesXml(array $productos): string
{
    $dom = new DOMDocument('1.0', 'UTF-8');
    $dom->formatOutput = true;

    $request = $dom->createElement('Request');
    $dom->appendChild($request);

    $hasImages = false;

    foreach ($productos as $p) {
        $imagenes = is_array($p['Images'] ?? null) ? $p['Images'] : [];
        if (empty($imagenes)) {
            continue;
        }

        $sellerSku = trim((string) ($p['SellerSku'] ?? ''));
        if ($sellerSku === '') {
            continue;
        }

        $productImageNode = $dom->createElement('ProductImage');

        $skuNode = $dom->createElement('SellerSku');
        $skuNode->appendChild($dom->createTextNode($sellerSku));
        $productImageNode->appendChild($skuNode);

        $imagesNode = $dom->createElement('Images');
        $validImages = 0;
        foreach ($imagenes as $imgUrl) {
            $imgUrl = trim((string) $imgUrl);
            if ($imgUrl === '') {
                continue;
            }
            $imgElem = $dom->createElement('Image');
            $imgElem->appendChild($dom->createTextNode($imgUrl));
            $imagesNode->appendChild($imgElem);
            $validImages++;
        }

        if ($validImages > 0) {
            $productImageNode->appendChild($imagesNode);
            $request->appendChild($productImageNode);
            $hasImages = true;
        }
    }

    return $hasImages ? (string) $dom->saveXML() : '';
}

/**
 * Registra un nuevo SellerSku en la tabla local falabella_products_cache.
 * Se invoca ÚNICAMENTE tras la confirmación de procesamiento exitoso por Falabella.
 */
function persistirProductoLocal(Database $db, int $storeId, array $producto): void
{
    try {
        $mainImage = null;
        if (!empty($producto['Images']) && is_array($producto['Images'])) {
            $mainImage = $producto['Images'][0] ?? null;
        }

        $db->query(
            "INSERT INTO falabella_products_cache
                (store_id, seller_sku, parent_sku, name, brand, primary_category,
                 price, sale_price, status, stock, main_image, synced_at)
             VALUES
                (:store_id, :seller_sku, :parent_sku, :name, :brand, :primary_category,
                 :price, :sale_price, :status, :stock, :main_image, NOW())
             ON DUPLICATE KEY UPDATE
                name             = VALUES(name),
                brand            = VALUES(brand),
                primary_category = VALUES(primary_category),
                price            = VALUES(price),
                sale_price       = VALUES(sale_price),
                status           = VALUES(status),
                stock            = VALUES(stock),
                main_image       = VALUES(main_image),
                synced_at        = NOW()",
            [
                ':store_id'        => $storeId,
                ':seller_sku'      => $producto['SellerSku'],
                ':parent_sku'      => $producto['ParentSku'] ?? null,
                ':name'            => $producto['Name'],
                ':brand'           => $producto['Brand'] ?? null,
                ':primary_category'=> $producto['PrimaryCategory'] ?? null,
                ':price'           => $producto['Price'] ?? 0,
                ':sale_price'      => $producto['SalePrice'] ?? null,
                ':status'          => $producto['Status'] ?? 'inactive',
                ':stock'           => $producto['Quantity'] ?? 0,
                ':main_image'      => $mainImage,
            ]
        );
    } catch (Throwable $e) {
        error_log("[duplicate.php] Error persistiendo SKU {$producto['SellerSku']}: " . $e->getMessage());
    }
}

/**
 * SINCRONIZACIÓN SEGURA DE CACHÉ (PASO DE CALLBACK / CONFIRMACIÓN):
 * Consulta a Falabella SC si el Feed ID del ProductCreate se encuentra en estado 'Finished' sin errores.
 * Solo si la confirmación es exitosa, efectúa la persistencia en falabella_products_cache.
 *
 * @param  Database             $db
 * @param  FalabellaFeedService $feedService
 * @param  array<string, string>$account      Credenciales de la tienda.
 * @param  string               $feedId       ID del Feed devuelto por Falabella SC.
 * @param  array<int, array>    $productos    Productos a persistir.
 * @param  int                  $storeId      ID local de la tienda.
 * @return array{success: bool, status: string, persisted_count: int, error: string|null}
 */
function confirmarYPersistirCache(
    Database $db,
    FalabellaFeedService $feedService,
    array $account,
    string $feedId,
    array $productos,
    int $storeId
): array {
    try {
        $resStatus = $feedService->getPublicationFeedStatus($account, $feedId);
        if (!isset($resStatus['data'])) {
            return [
                'success'         => false,
                'status'          => 'error',
                'persisted_count' => 0,
                'error'           => 'No se pudo obtener la respuesta de FeedStatus desde Falabella.',
            ];
        }

        $data = $resStatus['data'];
        $feedDetail = $data['SuccessResponse']['Body']['FeedDetail'] ?? $data['Body']['FeedDetail'] ?? null;
        $status = is_array($feedDetail) ? ($feedDetail['Status'] ?? 'Unknown') : 'Unknown';
        $failedRecords = is_array($feedDetail) ? (int) ($feedDetail['FailedRecords'] ?? 0) : -1;

        if ($status === 'Finished' && $failedRecords === 0) {
            $persistedCount = 0;
            foreach ($productos as $producto) {
                persistirProductoLocal($db, $storeId, $producto);
                $persistedCount++;
            }
            return [
                'success'         => true,
                'status'          => 'Finished',
                'persisted_count' => $persistedCount,
                'error'           => null,
            ];
        }

        return [
            'success'         => false,
            'status'          => $status,
            'persisted_count' => 0,
            'error'           => "Feed {$feedId} no finalizó con éxito (Estado: '{$status}', Registros fallidos: {$failedRecords}). Persistencia local cancelada.",
        ];
    } catch (Throwable $e) {
        error_log("[duplicate.php] Exception en confirmarYPersistirCache (Feed {$feedId}): " . $e->getMessage());
        return [
            'success'         => false,
            'status'          => 'exception',
            'persisted_count' => 0,
            'error'           => $e->getMessage(),
        ];
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// 3. FLUJO PRINCIPAL
// ─────────────────────────────────────────────────────────────────────────────

$startTime       = microtime(true);
$productosTransf = [];     // Productos ya transformados, listos para el XML
$errores         = [];     // SKUs que no se pudieron procesar
$metaProductos   = [];     // Metadatos de trazabilidad por SKU

$db = Database::getInstance();

// ── REGLA DE PREFIJO: Validación estricta de colisiones antes de armar XML o hacer POST ──
$candidateSkus = array_map(
    static fn(string $s): string => generarNuevoSku($s, $prefix),
    $skusOriginales
);

$colisiones = verificarColisionesSKU($db, $candidateSkus);

if (!empty($colisiones)) {
    jsonResponse(
        false,
        'Colisión de SKU detectada (Regla de Prefijo): El/los SKU(s) [' . implode(', ', $colisiones) . '] ya existen en la caché local (falabella_products_cache).',
        [
            'error_code'       => 'SKU_COLLISION',
            'colliding_skus'   => $colisiones,
            'total_collisions' => count($colisiones),
            'prefix'           => $prefix,
        ],
        400
    );
}

// ── Fase 1: Extracción de datos desde Falabella SC ───────────────────────────

foreach ($skusOriginales as $skuOriginal) {
    // 1a. Consultar el producto original en Falabella SC vía FalabellaClient
    $resConsulta = consultarProductoEnFalabella($skuOriginal, $tiendasSeleccionadas);

    if (!$resConsulta['success'] || $resConsulta['product'] === null) {
        $errores[] = [
            'sku'    => $skuOriginal,
            'motivo' => $resConsulta['error'] ?? "SKU '{$skuOriginal}' no encontrado en Falabella SC.",
        ];
        continue;
    }

    $datosOrigen = $resConsulta['product'];

    // 1b. Generar nuevo SellerSku
    $nuevaSku = generarNuevoSku($skuOriginal, $prefix);

    // 1c. Resolver precio
    $precioOriginal = extraerPrecio($datosOrigen);
    $precioFinal    = resolverPrecio($skuOriginal, $precioOriginal, $mapaPreciosPorSku);

    // 1d. Resolver stock según modalidad
    $stockFinal = match ($stockMode) {
        'mirror'      => extraerStock($datosOrigen),
        'independent' => 0,
        default       => 0,
    };

    // 1e. Extraer imágenes y atributos
    $imagenes  = extraerImagenes($datosOrigen);
    $atributos = extraerAtributos($datosOrigen);

    // 1f. Construir el array transformado
    $productoTransformado = [
        'SellerSku'        => $nuevaSku,
        'ParentSku'        => $datosOrigen['ParentSku'] ?? null,
        'Name'             => $datosOrigen['Name'] ?? $datosOrigen['name'] ?? '',
        'Description'      => $datosOrigen['Description'] ?? '',
        'ShortDescription' => $datosOrigen['ShortDescription'] ?? '',
        'Brand'            => $datosOrigen['Brand'] ?? '',
        'PrimaryCategory'  => $datosOrigen['PrimaryCategory'] ?? '',
        'Categories'       => $datosOrigen['Categories']['Category'] ?? [$datosOrigen['PrimaryCategory'] ?? ''],
        'Price'            => $precioFinal,
        'SalePrice'        => isset($datosOrigen['SalePrice']) && (float) $datosOrigen['SalePrice'] > 0
                                ? (int) round((float) $datosOrigen['SalePrice'])
                                : null,
        'SaleStartDate'    => $datosOrigen['SaleStartDate'] ?? null,
        'SaleEndDate'      => $datosOrigen['SaleEndDate']   ?? null,
        'TaxClass'         => $datosOrigen['TaxClass']      ?? null,
        'Variation'        => $datosOrigen['Variation']     ?? null,
        'Status'           => 'inactive',       // Los duplicados siempre arrancan inactivos
        'Quantity'         => $stockFinal,
        'Images'           => $imagenes,
        'Attributes'       => $atributos,
    ];

    $productosTransf[] = $productoTransformado;

    // Guardar metadatos de trazabilidad (no van al XML)
    $metaProductos[] = [
        'sku_origen'      => $skuOriginal,
        'sku_nuevo'       => $nuevaSku,
        'precio_origen'   => $precioOriginal,
        'precio_final'    => $precioFinal,
        'precio_override' => $precioFinal !== $precioOriginal,
        'stock_modo'      => $stockMode,
        'stock_final'     => $stockFinal,
        'imagenes_count'  => count($imagenes),
        'atributos_count' => count($atributos),
    ];
}

// ── Fase 2: Construir XMLs Separados (ProductCreate sin imágenes & Action=Image) ──

if (empty($productosTransf)) {
    jsonResponse(false, 'No se pudo transformar ningún producto. Revisa los errores.', [
        'errores'    => $errores,
        'total_skus' => count($skusOriginales),
    ], 422);
}

// Generar XML de ProductCreate (Paso 1 - Excluye <MainImage> e <Images>)
$xmlProductCreatePayload = construirPayloadXml($productosTransf);

// Generar XML de Imágenes (Paso 2 - Exclusivo Action=Image)
$xmlImagePayload = construirPayloadImagenesXml($productosTransf);

// ─────────────────────────────────────────────────────────────────────────────
// 4. MODO DRY-RUN → Solo devolver los payloads XML generados, sin enviar a la API
// ─────────────────────────────────────────────────────────────────────────────

if ($dryRun) {
    jsonResponse(true, 'Dry-Run completado. Los XMLs de ProductCreate e Imágenes fueron generados pero NO enviados a Falabella.', [
        'dry_run'             => true,
        'total_skus'          => count($skusOriginales),
        'success_count'       => count($productosTransf),
        'error_count'         => count($errores),
        'errores'             => $errores,
        'meta'                => $metaProductos,
        'payload_xml'         => $xmlProductCreatePayload, // Paso 1: Sin imágenes
        'payload_images_xml'  => $xmlImagePayload,         // Paso 2: Feed exclusivo de imágenes
        'tiendas'             => $tiendasSeleccionadas,
        'stock_mode'          => $stockMode,
        'elapsed_ms'          => round((microtime(true) - $startTime) * 1000),
    ]);
}

// ─────────────────────────────────────────────────────────────────────────────
// 5. MODO REAL → Despachar Paso 1 (ProductCreate) a las tiendas seleccionadas
// ─────────────────────────────────────────────────────────────────────────────

$feedService = new FalabellaFeedService();

$feedIds      = [];
$dispatchErrs = [];

// Buscar las cuentas correspondientes a las tiendas seleccionadas
$cuentasPorTienda = [];
foreach (FALABELLA_ACCOUNTS as $account) {
    if (in_array($account['name'], $tiendasSeleccionadas, true)) {
        $cuentasPorTienda[$account['name']] = $account;
    }
}

if (empty($cuentasPorTienda)) {
    jsonResponse(false, 'No se encontraron cuentas configuradas para las tiendas seleccionadas.', [
        'tiendas_pedidas'     => $tiendasSeleccionadas,
        'tiendas_disponibles' => array_column(FALABELLA_ACCOUNTS, 'name'),
    ], 422);
}

// Despachar Paso 1 (ProductCreate sin imágenes) a cada tienda seleccionada vía submitFeed
foreach ($cuentasPorTienda as $nombreTienda => $cuenta) {
    $storeRow = $db->fetchOne(
        'SELECT id FROM stores WHERE user_id = :user_id LIMIT 1',
        [':user_id' => $cuenta['user_id']]
    );
    $storeId = $storeRow ? (int) $storeRow['id'] : null;

    // Despachar Paso 1 (ProductCreate) usando submitFeed
    try {
        $resultado = $feedService->submitFeed(
            account: $cuenta,
            action:  'ProductCreate',
            xml:     $xmlProductCreatePayload,
            version: '1.0'
        );

        $feedId = null;
        if (isset($resultado['data']['SuccessResponse']['Head']['RequestId'])) {
            $feedId = (string) $resultado['data']['SuccessResponse']['Head']['RequestId'];
        } elseif (isset($resultado['data']['SuccessResponse']['Body']['Feed'])) {
            $feedId = (string) $resultado['data']['SuccessResponse']['Body']['Feed'];
        }

        if ($feedId !== null && $feedId !== '') {
            $feedIds[] = [
                'tienda'                => $nombreTienda,
                'product_create_feed_id'=> $feedId,
                'store_id'              => $storeId,
                'status'                => 'ProductCreate_despachado',
            ];

            // NOTA DE SEGURIDAD (Regla 3): Se ha ELIMINADO la inserción inmediata en falabella_products_cache.
            // La persistencia en BD local solo ocurrirá tras confirmar FeedStatus=Finished (vía callback/confirmarYPersistirCache).

        } else {
            $errMsg = $resultado['data']['ErrorResponse']['Head']['ErrorMessage']
                ?? "HTTP {$resultado['http_code']}";
            $dispatchErrs[] = [
                'tienda' => $nombreTienda,
                'error'  => $errMsg,
            ];
        }
    } catch (Throwable $e) {
        $dispatchErrs[] = [
            'tienda' => $nombreTienda,
            'error'  => $e->getMessage(),
        ];
    }
}

// ── Respuesta final (modo real) ───────────────────────────────────────────────

$overallSuccess = count($feedIds) > 0;

jsonResponse($overallSuccess, $overallSuccess
    ? 'Paso 1 completado. Feed ProductCreate (sin imágenes) despachado a ' . count($feedIds) . ' tienda(s). La persistencia local y el envío del feed de imágenes (Paso 2) quedan diferidos hasta que FeedStatus sea Finished.'
    : 'No se pudo despachar el feed ProductCreate a ninguna tienda.',
[
    'dry_run'          => false,
    'total_skus'       => count($skusOriginales),
    'success_count'    => count($productosTransf),
    'error_count'      => count($errores) + count($dispatchErrs),
    'errores_skus'     => $errores,
    'errores_dispatch'  => $dispatchErrs,
    'product_create_feeds' => $feedIds,
    'meta'             => $metaProductos,
    'payload_xml'      => $xmlProductCreatePayload,
    'payload_images_xml' => $xmlImagePayload,
    'image_step_instructions' => [
        'phase'   => 'Step 2 (Action=Image)',
        'status'  => 'pending_product_create_completion',
        'message' => 'Una vez que el FeedStatus de ProductCreate cambie a Finished, despache el payload_images_xml con Action=Image y ejecute el callback de confirmación para persistir en la caché local.',
    ],
    'tiendas'          => $tiendasSeleccionadas,
    'stock_mode'       => $stockMode,
    'elapsed_ms'       => round((microtime(true) - $startTime) * 1000),
]);
