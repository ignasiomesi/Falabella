<?php

declare(strict_types=1);

/**
 * modules/catalog/backend/duplicate.php
 *
 * Endpoint de creación masiva de duplicados (variantes) de productos existentes.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * FLUJO:
 *  1. Lee y valida el JSON del body del POST (prefijo, skus, opciones).
 *  2. Por cada SKU original, consulta el producto en Falabella vía GetProducts/cURL.
 *  3. Transforma los datos: nuevo SellerSku = prefijo + SKU original.
 *  4. Construye el XML completo con DOMDocument (estructura ProductCreate).
 *  5. Si dryRun=true → devuelve el XML sin enviarlo.
 *     Si dryRun=false → despacha via FalabellaFeedService->dispatchFeed() e
 *                        inserta en la tabla falabella_products_cache vía PDO.
 *
 * MODO DRY-RUN: Activo por defecto. Para ejecutar en real, el cliente debe
 * enviar explícitamente { "dry_run": false } en el payload JSON.
 *
 * Responde JSON con: success, message, payload_xml, feed_ids, stats.
 * ─────────────────────────────────────────────────────────────────────────────
 *
 * @author  Desarrollador Backend Senior
 * @version 1.0.0
 */

// ── Bootstrap ─────────────────────────────────────────────────────────────────

set_time_limit(120);
ini_set('memory_limit', '256M');

require_once dirname(__DIR__, 3) . '/config/config.php';
require_once dirname(__DIR__, 3) . '/src/Database.php';
require_once dirname(__DIR__, 3) . '/src/FalabellaClient.php';
require_once dirname(__DIR__, 3) . '/src/FalabellaFeedService.php';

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

// ── Función: respuesta JSON rápida ────────────────────────────────────────────

/**
 * Serializa la respuesta y termina la ejecución.
 *
 * @param bool   $success
 * @param string $message
 * @param array<string, mixed> $extra
 */
function jsonResponse(bool $success, string $message, array $extra = []): never
{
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
    jsonResponse(false, 'Body vacío. Envía un JSON con los parámetros requeridos.');
}

$input = json_decode($rawInput, true);
if (!is_array($input)) {
    jsonResponse(false, 'JSON inválido en el body de la petición.');
}

// Extraer y sanear parámetros
$prefix        = trim((string) ($input['prefix'] ?? ''));
$skusRaw       = $input['skus']           ?? [];
$priceOverrides= $input['price_overrides'] ?? [];
$storesRaw     = $input['stores']         ?? [];
$stockMode     = (string) ($input['stock_mode'] ?? 'independent'); // 'mirror' | 'independent'
$dryRun        = (bool) ($input['dry_run'] ?? true);  // SEGURIDAD: true por defecto

// Validaciones de negocio
if ($prefix === '') {
    jsonResponse(false, 'El parámetro "prefix" es obligatorio y no puede estar vacío.');
}
if (strlen($prefix) > 20) {
    jsonResponse(false, 'El prefijo no puede superar los 20 caracteres.');
}
if (!is_array($skusRaw) || empty($skusRaw)) {
    jsonResponse(false, 'El parámetro "skus" debe ser un array no vacío de strings.');
}

// Limpiar la lista de SKUs
$skusOriginales = array_values(array_filter(
    array_map('trim', array_map('strval', $skusRaw)),
    static fn(string $s): bool => $s !== ''
));

if (count($skusOriginales) === 0) {
    jsonResponse(false, 'No se encontraron SKUs válidos después de limpiar la lista.');
}
if (count($skusOriginales) > 500) {
    jsonResponse(false, 'Máximo 500 SKUs por operación. Recibidos: ' . count($skusOriginales));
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
    jsonResponse(false, 'Selecciona al menos una tienda válida: ' . implode(', ', $tiendasValidas));
}

$stockMode = in_array($stockMode, ['mirror', 'independent'], true) ? $stockMode : 'independent';

// ─────────────────────────────────────────────────────────────────────────────
// 2. FUNCIONES AUXILIARES
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Busca un SKU en las cuentas de Falabella SC reutilizando la clase FalabellaClient.
 * Recorre las cuentas configuradas (dando prioridad a las tiendas seleccionadas por el usuario)
 * hasta encontrar los datos completos del producto fuente.
 *
 * Captura y reporta los errores técnicos exactos (HTTP 4xx/5xx, credenciales inválidas, red)
 * para un debugging claro en el cliente.
 *
 * @param  string             $sku     SellerSku a consultar.
 * @param  array<int, string> $stores  Tiendas seleccionadas (opcional).
 * @return array{
 *     success: bool,
 *     product: array<string, mixed>|null,
 *     store: string|null,
 *     error: string|null
 * }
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
 * Falabella devuelve los precios como strings con o sin decimales.
 *
 * @param  array<string, mixed> $product
 * @return int Precio en entero (CLP no tiene decimales)
 */
function extraerPrecio(array $product): int
{
    // Campos candidatos según versión de la API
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
 * Útil para el modo "Stock Espejo".
 *
 * @param  array<string, mixed> $product
 * @return int Stock total disponible.
 */
function extraerStock(array $product): int
{
    // Intentar obtener desde BusinessUnits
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

    // Fallback: campo Quantity directo
    return (int) ($product['Quantity'] ?? 0);
}

/**
 * Extrae las imágenes de un producto de Falabella SC en el formato estándar.
 *
 * @param  array<string, mixed> $product
 * @return string[] Lista de URLs de imagen.
 */
function extraerImagenes(array $product): array
{
    $images = [];

    // Imagen principal
    $mainImage = trim((string) ($product['MainImage'] ?? $product['Image'] ?? ''));
    if ($mainImage !== '') {
        $images[] = $mainImage;
    }

    // Imágenes adicionales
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
 *
 * @param  array<string, mixed> $product
 * @return array<string, string> Mapa nombre_atributo => valor.
 */
function extraerAtributos(array $product): array
{
    $attrs = [];

    $attrSource = $product['Attributes']['Attribute'] ?? $product['Attribute'] ?? [];

    if (!empty($attrSource)) {
        // Si es un solo atributo (no array de arrays)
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
 * Genera el nuevo SellerSku concatenando prefijo + SKU original.
 *
 * @param  string $skuOriginal
 * @param  string $prefijo
 * @return string
 */
function generarNuevoSku(string $skuOriginal, string $prefijo): string
{
    return $prefijo . $skuOriginal;
}

/**
 * Determina el precio final a aplicar al duplicado.
 * Prioridad: override del mapa > precio heredado del origen.
 *
 * @param  string             $skuOriginal
 * @param  int                $precioOriginal
 * @param  array<string, int> $mapa
 * @return int
 */
function resolverPrecio(string $skuOriginal, int $precioOriginal, array $mapa): int
{
    if (isset($mapa[$skuOriginal]) && $mapa[$skuOriginal] > 0) {
        return $mapa[$skuOriginal];
    }

    return $precioOriginal;
}

/**
 * Construye el XML completo para Action=ProductCreate usando DOMDocument.
 * Solo incluye los campos que no son null para no generar nodos vacíos.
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

        // ── Campos escalares simples ──────────────────────────────────────────
        $camposEscalares = [
            'SellerSku', 'ParentSku', 'Name', 'Description', 'ShortDescription',
            'Brand', 'TaxClass', 'Variation',
            'Price', 'SalePrice', 'SaleStartDate', 'SaleEndDate',
            'PrimaryCategory', 'Status', 'Quantity', 'MainImage',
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

        // ── Categories ────────────────────────────────────────────────────────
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

        // ── Images ───────────────────────────────────────────────────────────
        if (!empty($p['Images'])) {
            $imagesNode = $dom->createElement('Images');
            $imagenes = is_array($p['Images']) ? $p['Images'] : [$p['Images']];
            $idx = 1;
            foreach ($imagenes as $imgUrl) {
                $imgUrl = trim((string) $imgUrl);
                if ($imgUrl === '') {
                    continue;
                }
                $imgElem = $dom->createElement('Image');
                $imgElem->setAttribute('index', (string) $idx++);
                $imgElem->appendChild($dom->createTextNode($imgUrl));
                $imagesNode->appendChild($imgElem);
            }
            $productNode->appendChild($imagesNode);
        }

        // ── Attributes (atributos de categoría) ───────────────────────────────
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
 * Registra el nuevo SellerSku en la tabla local falabella_products_cache
 * usando PDO tras un despacho exitoso.
 *
 * @param  Database             $db
 * @param  int                  $storeId   ID de la tienda en la tabla stores.
 * @param  array<string, mixed> $producto  Datos del producto duplicado.
 * @return void
 */
function persistirProductoLocal(Database $db, int $storeId, array $producto): void
{
    try {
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
                ':main_image'      => $producto['MainImage'] ?? null,
            ]
        );
    } catch (Throwable $e) {
        error_log("[duplicate.php] Error persistiendo SKU {$producto['SellerSku']}: " . $e->getMessage());
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// 3. FLUJO PRINCIPAL
// ─────────────────────────────────────────────────────────────────────────────

$startTime       = microtime(true);
$productosTransf = [];     // Productos ya transformados, listos para el XML
$errores         = [];     // SKUs que no se pudieron procesar
$metaProductos   = [];     // Metadatos de trazabilidad por SKU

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

    // 1f. Construir el array transformado (compatible con la estructura ProductCreate)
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
        'MainImage'        => $imagenes[0]      ?? null,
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

// ── Fase 2: Construir el XML ──────────────────────────────────────────────────

if (empty($productosTransf)) {
    jsonResponse(false, 'No se pudo transformar ningún producto. Revisa los errores.', [
        'errores'    => $errores,
        'total_skus' => count($skusOriginales),
    ]);
}

$xmlPayload = construirPayloadXml($productosTransf);

// ─────────────────────────────────────────────────────────────────────────────
// 4. MODO DRY-RUN → Solo devolver el payload, sin enviar a la API
// ─────────────────────────────────────────────────────────────────────────────

if ($dryRun) {
    jsonResponse(true, 'Dry-Run completado. El XML fue generado pero NO enviado a Falabella.', [
        'dry_run'      => true,
        'total_skus'   => count($skusOriginales),
        'success_count'=> count($productosTransf),
        'error_count'  => count($errores),
        'errores'      => $errores,
        'meta'         => $metaProductos,
        'payload_xml'  => $xmlPayload,
        'tiendas'      => $tiendasSeleccionadas,
        'stock_mode'   => $stockMode,
        'elapsed_ms'   => round((microtime(true) - $startTime) * 1000),
    ]);
}

// ─────────────────────────────────────────────────────────────────────────────
// 5. MODO REAL → Despachar a las tiendas seleccionadas y persistir en BD
// ─────────────────────────────────────────────────────────────────────────────

$feedService = new FalabellaFeedService();
$db          = Database::getInstance();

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
        'tiendas_pedidas'   => $tiendasSeleccionadas,
        'tiendas_disponibles' => array_column(FALABELLA_ACCOUNTS, 'name'),
    ]);
}

// Despachar el mismo payload XML a cada tienda seleccionada
foreach ($cuentasPorTienda as $nombreTienda => $cuenta) {
    // Obtener el store_id local para el log y la persistencia
    $storeRow = $db->fetchOne(
        'SELECT id FROM stores WHERE user_id = :user_id LIMIT 1',
        [':user_id' => $cuenta['user_id']]
    );
    $storeId = $storeRow ? (int) $storeRow['id'] : null;

    // Despachar via FalabellaFeedService
    // NOTA: La API de Falabella usa 'ProductUpdate' para el endpoint de feeds.
    //       Para ProductCreate, algunos sellers usan el mismo endpoint con Action=ProductCreate.
    //       Verifica con tu Account Manager el endpoint correcto para tu región.
    $resultado = $feedService->dispatchFeed(
        account:   $cuenta,
        xmlPayload: $xmlPayload,
        feedType:  'ProductCreate',
        storeId:   $storeId
    );

    if ($resultado['success'] && $resultado['feed_id']) {
        $feedIds[] = [
            'tienda'  => $nombreTienda,
            'feed_id' => $resultado['feed_id'],
        ];

        // ── Persistir en BD local ─────────────────────────────────────────────
        if ($storeId !== null) {
            foreach ($productosTransf as $producto) {
                persistirProductoLocal($db, $storeId, $producto);
            }
        }

    } else {
        $dispatchErrs[] = [
            'tienda' => $nombreTienda,
            'error'  => $resultado['error'] ?? "HTTP {$resultado['http_code']}",
        ];
    }
}

// ── Respuesta final (modo real) ───────────────────────────────────────────────

$overallSuccess = count($feedIds) > 0;

jsonResponse($overallSuccess, $overallSuccess
    ? 'Duplicación completada. Feeds despachados a ' . count($feedIds) . ' tienda(s).'
    : 'No se pudo despachar el feed a ninguna tienda.',
[
    'dry_run'        => false,
    'total_skus'     => count($skusOriginales),
    'success_count'  => count($productosTransf),
    'error_count'    => count($errores) + count($dispatchErrs),
    'errores_skus'   => $errores,
    'errores_dispatch'=> $dispatchErrs,
    'feed_ids'       => $feedIds,
    'meta'           => $metaProductos,
    'payload_xml'    => $xmlPayload,
    'tiendas'        => $tiendasSeleccionadas,
    'stock_mode'     => $stockMode,
    'elapsed_ms'     => round((microtime(true) - $startTime) * 1000),
]);
