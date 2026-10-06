<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/SpreadsheetParser.php';

/**
 * FalabellaUpdateService.php
 *
 * Servicio para gestión de actualizaciones de precios hacia Falabella Seller Center.
 *
 * Responsabilidades:
 *  1. Parsear planillas de precios (Excel/CSV) con normalización CLP.
 *  2. Aplicar el Escudo Anti-Fraude (Floor Price, Tope de Oferta, Vigencia automática).
 *  3. Expandir SKUs Padre a sus variantes hijas en la BD local.
 *  4. Actualizar precios en la tabla store_inventory (dry-run o real).
 */
class FalabellaUpdateService
{
    // ── Constantes del Escudo Anti-Fraude ────────────────────────────────────

    /** Precio mínimo absoluto aceptado en CLP */
    private const FLOOR_PRICE = 1_990;

    /** Porcentaje mínimo del precio de oferta respecto al precio normal (40%) */
    private const MIN_SALE_RATIO = 0.40;

    /** Días de vigencia automática cuando no se especifican fechas */
    private const AUTO_SALE_DAYS = 7;

    // ── Alias de columnas permitidas en las planillas ─────────────────────────

    private const COL_SKU       = ['sku', 'seller_sku', 'sellersku', 'código', 'codigo', 'variante'];
    private const COL_PRICE     = ['precio normal', 'precio_normal', 'price', 'regular_price', 'valor normal', 'precio'];
    private const COL_SALE      = ['precio oferta', 'precio_oferta', 'sale_price', 'saleprice', 'oferta', 'precio especial'];
    private const COL_DATE_FROM = ['fecha inicio oferta', 'fecha_inicio_oferta', 'fecha inicio', 'fecha_inicio', 'date_from', 'inicio oferta', 'start_date'];
    private const COL_DATE_TO   = ['fecha fin oferta', 'fecha_fin_oferta', 'fecha fin', 'fecha_fin', 'date_to', 'fin oferta', 'end_date'];

    private Database $db;

    public function __construct()
    {
        $this->db = Database::getInstance();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 1. PARSER DE PLANILLAS
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Parsea una planilla de precios (precios_15.xlsx / precios_35.xlsx o CSV).
     *
     * @param string $filePath    Ruta al archivo temporal
     * @param string $originalName Nombre original para detectar extensión
     * @return array{
     *   valid: array<int, array{sku:string, price:int, sale_price:int|null, date_from:string|null, date_to:string|null}>,
     *   rejected: array<int, array{sku:string, reason:string, raw:array<string,string>}>,
     *   summary: array{total_raw:int, total_valid:int, total_rejected:int, min_price:int|null, max_discount_pct:float|null}
     * }
     */
    public function parsePriceFile(string $filePath, string $originalName = ''): array
    {
        $rows = SpreadsheetParser::parse($filePath, $originalName);

        if (empty($rows)) {
            return $this->emptyParseResult();
        }

        // Normalizar encabezados (lowercase sin espacios dobles)
        $normalizedRows = [];
        foreach ($rows as $row) {
            $norm = [];
            foreach ($row as $key => $value) {
                $norm[mb_strtolower(trim((string) $key))] = (string) $value;
            }
            $normalizedRows[] = $norm;
        }

        // Detectar columnas del archivo
        $firstRow = $normalizedRows[0] ?? [];
        $headers  = array_keys($firstRow);

        $colSku      = $this->detectColumn($headers, self::COL_SKU);
        $colPrice    = $this->detectColumn($headers, self::COL_PRICE);
        $colSale     = $this->detectColumn($headers, self::COL_SALE);
        $colDateFrom = $this->detectColumn($headers, self::COL_DATE_FROM);
        $colDateTo   = $this->detectColumn($headers, self::COL_DATE_TO);

        if ($colSku === null || $colPrice === null) {
            throw new InvalidArgumentException(
                'La planilla no contiene las columnas requeridas: SKU y Precio Normal. ' .
                'Columnas detectadas: ' . implode(', ', $headers)
            );
        }

        $valid    = [];
        $rejected = [];

        foreach ($normalizedRows as $idx => $row) {
            $rawSku = trim((string) ($row[$colSku] ?? ''));
            if ($rawSku === '') {
                continue; // Fila vacía, ignorar
            }

            $rawPrice = (string) ($row[$colPrice] ?? '');
            $rawSale  = $colSale    ? (string) ($row[$colSale] ?? '')     : '';
            $rawFrom  = $colDateFrom ? (string) ($row[$colDateFrom] ?? '') : '';
            $rawTo    = $colDateTo   ? (string) ($row[$colDateTo] ?? '')   : '';

            // Normalizar moneda CLP
            $price    = $this->parseCLP($rawPrice);
            $saleRaw  = $this->parseCLP($rawSale);

            // ── ESCUDO ANTI-FRAUDE ────────────────────────────────────────
            $fraudResult = $this->applyAntifraudRules(
                sku:       $rawSku,
                price:     $price,
                saleRaw:   $saleRaw,
                rawFrom:   $rawFrom,
                rawTo:     $rawTo,
                rowIndex:  $idx + 2,
                rawRow:    $row
            );

            if ($fraudResult === null) {
                // Rechazado por Floor Price (precio normal inválido → se agregó a rejected dentro)
                $rejected[] = [
                    'sku'    => $rawSku,
                    'reason' => "Precio normal ({$rawPrice}) inválido o inferior al piso $" . number_format(self::FLOOR_PRICE, 0, ',', '.') . " CLP",
                    'raw'    => $row,
                ];
                continue;
            }

            if ($fraudResult['rejected_sale'] ?? false) {
                $rejected[] = [
                    'sku'    => $rawSku,
                    'reason' => $fraudResult['rejected_sale_reason'],
                    'raw'    => $row,
                    'note'   => 'Precio normal conservado, oferta descartada.',
                ];
                // No hacemos continue: el registro válido sin oferta se agrega abajo
            }

            $valid[] = [
                'sku'       => $rawSku,
                'price'     => $fraudResult['price'],
                'sale_price' => $fraudResult['sale_price'],
                'date_from'  => $fraudResult['date_from'],
                'date_to'    => $fraudResult['date_to'],
            ];
        }

        return $this->buildParseResult($valid, $rejected);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 2. ESCUDO ANTI-FRAUDE
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Aplica las reglas de validación de precios.
     * Retorna null si el precio normal debe ser rechazado completamente.
     *
     * @return array{
     *   price: int,
     *   sale_price: int|null,
     *   date_from: string|null,
     *   date_to: string|null,
     *   rejected_sale: bool,
     *   rejected_sale_reason: string
     * }|null
     */
    private function applyAntifraudRules(
        string $sku,
        int|null $price,
        int|null $saleRaw,
        mixed $rawFrom,
        mixed $rawTo,
        int $rowIndex,
        array $rawRow
    ): array|null {

        // Regla 1: Floor Price — precio normal obligatorio ≥ $1.990
        if ($price === null || $price < self::FLOOR_PRICE) {
            return null; // Rechazar toda la fila
        }

        $salePrice    = null;
        $dateFrom     = null;
        $dateTo       = null;
        $rejectedSale = false;
        $rejectedReason = '';

        if ($saleRaw !== null && $saleRaw > 0) {
            // Regla 2a: SalePrice debe ser estrictamente menor que Price
            if ($saleRaw >= $price) {
                $rejectedSale   = true;
                $rejectedReason = "SKU {$sku} (fila {$rowIndex}): Precio oferta (\${$saleRaw}) debe ser menor al precio normal (\${$price}). Oferta descartada.";
            }
            // Regla 2b: SalePrice debe ser ≥ 40% de Price
            elseif ($saleRaw < (int) floor($price * self::MIN_SALE_RATIO)) {
                $minAllowed     = (int) floor($price * self::MIN_SALE_RATIO);
                $rejectedSale   = true;
                $rejectedReason = "SKU {$sku} (fila {$rowIndex}): Precio oferta (\${$saleRaw}) inferior al 40% del precio normal (\${$minAllowed} mínimo). Oferta descartada.";
            }
            // Regla 3: Floor Price también aplica al precio de oferta
            elseif ($saleRaw < self::FLOOR_PRICE) {
                $rejectedSale   = true;
                $rejectedReason = "SKU {$sku} (fila {$rowIndex}): Precio oferta (\${$saleRaw}) inferior al piso absoluto $" . number_format(self::FLOOR_PRICE, 0, ',', '.') . ". Oferta descartada.";
            } else {
                $salePrice = $saleRaw;

                // Regla 4: Vigencia automática (transformación a ISO 8601 UTC)
                $parsedFrom = $this->parseDate((string) $rawFrom, false);
                $parsedTo   = $this->parseDate((string) $rawTo, true);

                if ($parsedFrom === null && $parsedTo === null) {
                    // Sin fechas → asumir hoy + 7 días (UTC ISO 8601)
                    $now      = new DateTimeImmutable('now', new DateTimeZone('UTC'));
                    $dateFrom = $now->format('Y-m-d\TH:i:s\Z');
                    $dateTo   = $now->modify('+' . self::AUTO_SALE_DAYS . ' days')->format('Y-m-d\TH:i:s\Z');
                } elseif ($parsedFrom !== null && $parsedTo === null) {
                    $dateFrom = $parsedFrom;
                    $dtFrom   = new DateTimeImmutable($parsedFrom, new DateTimeZone('UTC'));
                    $dateTo   = $dtFrom->modify('+' . self::AUTO_SALE_DAYS . ' days')->format('Y-m-d\TH:i:s\Z');
                } elseif ($parsedFrom === null && $parsedTo !== null) {
                    $now      = new DateTimeImmutable('now', new DateTimeZone('UTC'));
                    $dateFrom = $now->format('Y-m-d\TH:i:s\Z');
                    $dateTo   = $parsedTo;
                } else {
                    $dateFrom = $parsedFrom;
                    $dateTo   = $parsedTo;
                }
            }
        }

        return [
            'price'               => $price,
            'sale_price'          => $salePrice,
            'date_from'           => $dateFrom,
            'date_to'             => $dateTo,
            'rejected_sale'       => $rejectedSale,
            'rejected_sale_reason' => $rejectedReason,
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 3. EXPANSIÓN DE SKU PADRE
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Dado un array de ítems parseados, expande cada SKU Padre a sus variantes hijas.
     * Un SKU es "padre" si coincide con products.parent_sku y tiene más de 1 variante
     * en store_inventory. Si es una variante hija, se devuelve tal cual.
     *
     * @param array<int, array{sku:string, price:int, ...}> $items
     * @return array<int, array{sku:string, price:int, sale_price:int|null, date_from:string|null, date_to:string|null, expanded_from?:string}>
     */
    public function expandParentSkus(array $items): array
    {
        if (empty($items)) {
            return [];
        }

        $expanded = [];

        foreach ($items as $item) {
            $sku = strtoupper(trim((string) ($item['sku'] ?? '')));

            // Buscar si es un SKU Padre en la tabla products
            $parentRow = $this->db->fetchOne(
                'SELECT id FROM products WHERE UPPER(parent_sku) = :sku',
                [':sku' => $sku]
            );

            if ($parentRow !== false) {
                // Obtener todas las variantes de este padre
                $variants = $this->db->fetchAll(
                    'SELECT si.seller_sku
                     FROM store_inventory si
                     WHERE si.product_id = :product_id',
                    [':product_id' => (int) $parentRow['id']]
                );

                if (count($variants) > 1) {
                    // Es un padre con múltiples variantes → expandir
                    foreach ($variants as $variant) {
                        $expanded[] = array_merge($item, [
                            'sku'           => $variant['seller_sku'],
                            'expanded_from' => $sku,
                        ]);
                    }
                    continue;
                }
            }

            // Es una variante hija o producto sin expansión
            $expanded[] = $item;
        }

        return $expanded;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 4. ACTUALIZACIÓN DE PRECIOS EN BD LOCAL
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Actualiza los precios en store_inventory para los ítems dados.
     * En modo dry-run solo simula sin persistir cambios.
     *
     * @param array<int, array{sku:string, price:int, sale_price:int|null, ...}> $items
     * @param bool $dryRun Si true, no persiste nada
     * @return array{
     *   updated: int,
     *   skipped: int,
     *   not_found: array<string>,
     *   dry_run: bool
     * }
     */
    public function updateLocalPrices(array $items, bool $dryRun = true): array
    {
        $updated  = 0;
        $skipped  = 0;
        $notFound = [];

        foreach ($items as $item) {
            $sku       = trim((string) ($item['sku'] ?? ''));
            $price     = (int) $item['price'];
            $salePrice = isset($item['sale_price']) && $item['sale_price'] !== null
                ? (int) $item['sale_price']
                : null;

            // Verificar que el SKU existe en inventario
            $row = $this->db->fetchOne(
                'SELECT id FROM store_inventory WHERE seller_sku = :sku LIMIT 1',
                [':sku' => $sku]
            );

            if ($row === false) {
                $notFound[] = $sku;
                $skipped++;
                continue;
            }

            if (!$dryRun) {
                $this->db->query(
                    'UPDATE store_inventory
                     SET regular_price = :price, sale_price = :sale_price
                     WHERE seller_sku = :sku',
                    [
                        ':price'      => $price,
                        ':sale_price' => $salePrice,
                        ':sku'        => $sku,
                    ]
                );
            }

            $updated++;
        }

        return [
            'updated'   => $updated,
            'skipped'   => $skipped,
            'not_found' => $notFound,
            'dry_run'   => $dryRun,
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // HELPERS PRIVADOS
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Detecta qué columna del encabezado corresponde a un campo semántico.
     */
    private function detectColumn(array $headers, array $aliases): ?string
    {
        // 1. Coincidencia exacta
        foreach ($headers as $header) {
            $normalized = mb_strtolower(trim((string) $header));
            foreach ($aliases as $alias) {
                if ($normalized === mb_strtolower((string) $alias)) {
                    return (string) $header;
                }
            }
        }
        // 2. Coincidencia parcial
        foreach ($headers as $header) {
            $normalized = mb_strtolower(trim((string) $header));
            foreach ($aliases as $alias) {
                $aliasNorm = mb_strtolower((string) $alias);
                if (str_contains($normalized, $aliasNorm)) {
                    // Evitar que "precio oferta" coincida con el alias "precio" de precio normal
                    if ($aliasNorm === 'precio' && str_contains($normalized, 'oferta')) {
                        continue;
                    }
                    return (string) $header;
                }
            }
        }
        return null;
    }

    /**
     * Normaliza una cadena monetaria a entero CLP limpio.
     * Elimina $, puntos de miles, comas decimales, espacios.
     * Retorna null si el string está vacío o no es un número válido.
     */
    private function parseCLP(mixed $value): ?int
    {
        $valStr = trim((string) ($value ?? ''));
        if ($valStr === '') {
            return null;
        }

        // Eliminar símbolo $, espacios, puntos de miles (Chile usa punto como separador de miles)
        $cleaned = preg_replace('/[$\s]/', '', $valStr);

        // Si tiene coma decimal al final (ej "1.990,00") → eliminar decimales CLP
        if (preg_match('/^[\d.]+,\d{2}$/', $cleaned ?? '')) {
            $cleaned = preg_replace('/,\d{2}$/', '', $cleaned);
        }

        // Eliminar puntos de miles
        $cleaned = str_replace('.', '', $cleaned ?? '');

        // Eliminar cualquier coma restante
        $cleaned = str_replace(',', '', $cleaned ?? '');

        if (!ctype_digit($cleaned ?? '')) {
            return null;
        }

        return (int) $cleaned;
    }

    /**
     * Intenta parsear una fecha en múltiples formatos y devuelve ISO 8601 UTC.
     * Retorna null si la cadena está vacía o no es parseable.
     *
     * @param mixed $value Cadena con la fecha a parsear (ej. YYYY-MM-DD)
     * @param bool $isEndDate Si es true y se ingresa solo fecha (sin hora), se asigna 23:59:59 UTC
     */
    private function parseDate(mixed $value, bool $isEndDate = false): ?string
    {
        $valStr = trim((string) ($value ?? ''));
        if ($valStr === '') {
            return null;
        }

        $utc = new DateTimeZone('UTC');

        // 1. Formato YYYY-MM-DD (solo fecha)
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $valStr)) {
            $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $valStr, $utc);
            if ($dt !== false) {
                if ($isEndDate) {
                    $dt = $dt->setTime(23, 59, 59);
                }
                return $dt->format('Y-m-d\TH:i:s\Z');
            }
        }

        // 2. Formato DD/MM/YYYY o DD-MM-YYYY (solo fecha)
        if (preg_match('/^\d{1,2}[\/-]\d{1,2}[\/-]\d{4}$/', $valStr)) {
            $delimiter = str_contains($valStr, '/') ? '/' : '-';
            $fmt = "!d{$delimiter}m{$delimiter}Y";
            $dt = DateTimeImmutable::createFromFormat($fmt, $valStr, $utc);
            if ($dt !== false) {
                if ($isEndDate) {
                    $dt = $dt->setTime(23, 59, 59);
                }
                return $dt->format('Y-m-d\TH:i:s\Z');
            }
        }

        // 3. Formatos con hora sin offset explícito (asumen UTC)
        $formatsWithTime = [
            'Y-m-d H:i:s',
            'Y-m-d H:i',
            'd/m/Y H:i:s',
            'd/m/Y H:i',
            'd-m-Y H:i:s',
            'd-m-Y H:i',
        ];
        foreach ($formatsWithTime as $fmt) {
            $dt = DateTimeImmutable::createFromFormat($fmt, $valStr, $utc);
            if ($dt !== false) {
                return $dt->format('Y-m-d\TH:i:s\Z');
            }
        }

        // 4. Intento genérico con DateTimeImmutable (cubre ISO 8601 con T, Z, offset timezone)
        try {
            $dt = new DateTimeImmutable($valStr);
            $dt = $dt->setTimezone($utc);
            return $dt->format('Y-m-d\TH:i:s\Z');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Construye el resumen estadístico del resultado del parseo.
     *
     * @param array<int, array{price:int, sale_price:int|null, ...}> $valid
     * @param array<int, array{...}> $rejected
     */
    private function buildParseResult(array $valid, array $rejected): array
    {
        $minPrice      = null;
        $maxDiscountPct = null;

        foreach ($valid as $item) {
            if ($minPrice === null || $item['price'] < $minPrice) {
                $minPrice = $item['price'];
            }

            if ($item['sale_price'] !== null && $item['price'] > 0) {
                $discountPct = (1 - $item['sale_price'] / $item['price']) * 100;
                if ($maxDiscountPct === null || $discountPct > $maxDiscountPct) {
                    $maxDiscountPct = round($discountPct, 1);
                }
            }
        }

        return [
            'valid'    => $valid,
            'rejected' => $rejected,
            'summary'  => [
                'total_raw'        => count($valid) + count($rejected),
                'total_valid'      => count($valid),
                'total_rejected'   => count($rejected),
                'min_price'        => $minPrice,
                'max_discount_pct' => $maxDiscountPct,
            ],
        ];
    }

    /** Resultado vacío estandarizado */
    private function emptyParseResult(): array
    {
        return [
            'valid'    => [],
            'rejected' => [],
            'summary'  => [
                'total_raw'        => 0,
                'total_valid'      => 0,
                'total_rejected'   => 0,
                'min_price'        => null,
                'max_discount_pct' => null,
            ],
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // ACCESO A CONSTANTES (para tests / exposición)
    // ─────────────────────────────────────────────────────────────────────────

    public static function getFloorPrice(): int
    {
        return self::FLOOR_PRICE;
    }

    public static function getMinSaleRatio(): float
    {
        return self::MIN_SALE_RATIO;
    }
}
