<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/FalabellaClient.php';

/**
 * FalabellaFeedService.php
 *
 * Servicio integral para:
 *  1. Generar XML estructurado para feeds de Falabella Seller Center.
 *  2. Firmar peticiones con HMAC-SHA256 (Action=Feed).
 *  3. Despachar feeds vía HTTP POST con manejo de lotes (batching).
 *  4. Consultar estado de feeds (Action=FeedStatus).
 *  5. Registrar logs en tabla MySQL feed_logs.
 */
class FalabellaFeedService
{
    private const MAX_RETRIES     = 3;
    private const RETRY_DELAY_US  = 600_000;
    private const CONNECT_TIMEOUT = 10;
    private const REQUEST_TIMEOUT = 60;
    public  const DEFAULT_BATCH   = 1000; // Límite seguro por feed

    /** Explicit publication operation. Legacy dispatchFeed remains ProductUpdate. */
    public function submitFeed(array $account, string $action, string $xml, string $version): array
    {
        if (!in_array($action,['ProductCreate','Image'],true) || $version !== '1.0') {
            throw new InvalidArgumentException('Operación de publicación no permitida.');
        }
        $url=$this->client->buildSignedUrl($action, [], $account['user_id'], $account['api_key'], $version);
        return $this->publicationRequest($url, $xml);
    }

    public function getPublicationFeedStatus(array $account, string $feedId): array
    {
        $url=$this->client->buildSignedUrl('FeedStatus', ['FeedID'=>$feedId], $account['user_id'], $account['api_key'], '1.0');
        return $this->publicationRequest($url, null);
    }

    /** Single attempt, no redirects, no database logging, no raw transport errors. */
    protected function publicationRequest(string $url, ?string $xml): array
    {
        if (defined('PUBLICATION_TEST_NO_NETWORK') && PUBLICATION_TEST_NO_NETWORK === true) {
            throw new LogicException('Real publication transport is forbidden in tests. Inject a fake transport.');
        }
        $ch=curl_init($url);
        $options=[CURLOPT_RETURNTRANSFER=>true, CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_CONNECTTIMEOUT=>self::CONNECT_TIMEOUT, CURLOPT_TIMEOUT=>self::REQUEST_TIMEOUT,
            CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/xml; charset=utf-8']];
        if ($xml!==null) { $options[CURLOPT_POST]=true; $options[CURLOPT_POSTFIELDS]=$xml; }
        curl_setopt_array($ch,$options);
        $raw=curl_exec($ch); $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); $failed=curl_errno($ch)!==0;
        curl_close($ch);
        return ['http_code'=>$http,'transport_error'=>$failed,'data'=>$raw===false?null:json_decode($raw,true)];
    }

    private string $apiUrl;
    private string $apiVersion;
    private FalabellaClient $client;

    public function __construct(
        string $apiUrl     = FALABELLA_API_URL,
        string $apiVersion = FALABELLA_API_VERSION
    ) {
        $this->apiUrl     = $apiUrl;
        $this->apiVersion = $apiVersion;
        $this->client     = new FalabellaClient($apiUrl, $apiVersion);
    }

    // ── 1. Generadores de XML ────────────────────────────────────────────────

    /**
     * Construye el XML para actualización masiva de stock (Falabella Chile - OperatorCode facl).
     *
     * @param array<int, array{seller_sku: string, quantity: int}> $items
     * @param string $operatorCode Código de operador (default 'facl' para Falabella Chile)
     * @return string XML listo para despachar
     */
    public function buildStockFeedXml(array $items, string $operatorCode = 'facl'): string
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $request = $dom->createElement('Request');
        $dom->appendChild($request);

        foreach ($items as $item) {
            $sku = trim((string) ($item['seller_sku'] ?? ''));
            if ($sku === '') {
                continue;
            }
            $qty = max(0, (int) ($item['quantity'] ?? 0));

            $product = $dom->createElement('Product');

            $sellerSkuElem = $dom->createElement('SellerSku');
            $sellerSkuElem->appendChild($dom->createTextNode($sku));
            $product->appendChild($sellerSkuElem);

            // BusinessUnits > BusinessUnit > OperatorCode & Stock
            $businessUnits = $dom->createElement('BusinessUnits');
            $businessUnit  = $dom->createElement('BusinessUnit');

            $operatorElem  = $dom->createElement('OperatorCode', $operatorCode);
            $stockElem     = $dom->createElement('Stock', (string) $qty);

            $businessUnit->appendChild($operatorElem);
            $businessUnit->appendChild($stockElem);
            $businessUnits->appendChild($businessUnit);
            $product->appendChild($businessUnits);

            $request->appendChild($product);
        }

        return (string) $dom->saveXML();
    }

    /**
     * Construye el XML para actualización de precios (ProductUpdate — precio).
     *
     * Formato oficial Falabella Seller Center:
     *   <Request>
     *     <Product>
     *       <SellerSku>XXX</SellerSku>
     *       <BusinessUnits>
     *         <BusinessUnit>
     *           <OperatorCode>facl</OperatorCode>
     *           <Price>10000</Price>
     *           <SalePrice>8500</SalePrice>           <!-- Opcional -->
     *           <SalePriceStartDate>2026-01-01T00:00:00Z</SalePriceStartDate>  <!-- Opcional -->
     *           <SalePriceEndDate>2026-01-08T00:00:00Z</SalePriceEndDate>      <!-- Opcional -->
     *         </BusinessUnit>
     *       </BusinessUnits>
     *     </Product>
     *   </Request>
     *
     * @param array<int, array{
     *   sku: string,
     *   price: int,
     *   sale_price: int|null,
     *   date_from: string|null,
     *   date_to: string|null
     * }> $items Ítems de precio validados
     * @param string $operatorCode Código de operador (default 'facl' = Falabella Chile)
     * @return string XML listo para despachar via ProductUpdate
     */
    public function buildPriceFeedXml(array $items, string $operatorCode = 'facl'): string
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $request = $dom->createElement('Request');
        $dom->appendChild($request);

        foreach ($items as $item) {
            $sku = trim((string) ($item['sku'] ?? ''));
            if ($sku === '') {
                continue;
            }

            $price = (int) ($item['price'] ?? 0);
            if ($price <= 0) {
                continue;
            }

            $product = $dom->createElement('Product');

            // <SellerSku>
            $sellerSkuElem = $dom->createElement('SellerSku');
            $sellerSkuElem->appendChild($dom->createTextNode($sku));
            $product->appendChild($sellerSkuElem);

            // <BusinessUnits><BusinessUnit>
            $businessUnits = $dom->createElement('BusinessUnits');
            $businessUnit  = $dom->createElement('BusinessUnit');

            // <OperatorCode>facl</OperatorCode>
            $businessUnit->appendChild($dom->createElement('OperatorCode', $operatorCode));

            // <Price>
            $businessUnit->appendChild($dom->createElement('Price', (string) $price));

            // <SalePrice> + fechas (solo si vienen válidos)
            $salePrice = isset($item['sale_price']) && is_int($item['sale_price']) && $item['sale_price'] > 0
                ? $item['sale_price']
                : null;

            if ($salePrice !== null) {
                $businessUnit->appendChild($dom->createElement('SalePrice', (string) $salePrice));

                $dateFrom = trim((string) ($item['date_from'] ?? ''));
                $dateTo   = trim((string) ($item['date_to'] ?? ''));

                if ($dateFrom !== '') {
                    $businessUnit->appendChild($dom->createElement('SalePriceStartDate', $dateFrom));
                }
                if ($dateTo !== '') {
                    $businessUnit->appendChild($dom->createElement('SalePriceEndDate', $dateTo));
                }
            }

            $businessUnits->appendChild($businessUnit);
            $product->appendChild($businessUnits);
            $request->appendChild($product);
        }

        return (string) $dom->saveXML();
    }

    /**
     * Construye el XML para activación o desactivación de estado.
     *
     * @param array<int, string|array{seller_sku: string}> $items
     * @param string $status 'active' | 'inactive'
     * @param bool $setZeroStock Si es true y status es inactive, también envía Stock=0
     * @param string $operatorCode 'facl' por defecto
     * @return string
     */
    public function buildStatusFeedXml(
        array $items,
        string $status = 'active',
        bool $setZeroStock = false,
        string $operatorCode = 'facl',
        ?int $customStock = null
    ): string {
        $status = strtolower($status) === 'active' ? 'active' : 'inactive';

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $request = $dom->createElement('Request');
        $dom->appendChild($request);

        foreach ($items as $item) {
            $sku = is_array($item) ? ($item['seller_sku'] ?? '') : (string) $item;
            $sku = trim($sku);
            if ($sku === '') {
                continue;
            }

            $product = $dom->createElement('Product');

            $sellerSkuElem = $dom->createElement('SellerSku');
            $sellerSkuElem->appendChild($dom->createTextNode($sku));
            $product->appendChild($sellerSkuElem);

            $businessUnits = $dom->createElement('BusinessUnits');
            $businessUnit  = $dom->createElement('BusinessUnit');

            $operatorElem  = $dom->createElement('OperatorCode', $operatorCode);
            $statusElem    = $dom->createElement('Status', $status);

            $businessUnit->appendChild($operatorElem);
            $businessUnit->appendChild($statusElem);

            $itemStock = (is_array($item) && isset($item['stock'])) ? (int) $item['stock'] : $customStock;
            if ($itemStock !== null) {
                $stockElem = $dom->createElement('Stock', (string) max(0, $itemStock));
                $businessUnit->appendChild($stockElem);
            } elseif ($status === 'inactive' && $setZeroStock) {
                $stockElem = $dom->createElement('Stock', '0');
                $businessUnit->appendChild($stockElem);
            }

            $businessUnits->appendChild($businessUnit);
            $product->appendChild($businessUnits);

            $request->appendChild($product);
        }

        return (string) $dom->saveXML();
    }

    // ── 2. Despacho HTTP POST de Feeds con HMAC-SHA256 ───────────────────────

    /**
     * Envía un payload XML firmado a Falabella Seller Center.
     * En Falabella SC API, la acción para enviar cambios y generar un Feed es ProductUpdate.
     *
     * @param array<string, string> $account Credenciales de la tienda [name, user_id, api_key]
     * @param string $xmlPayload
     * @param string $feedType Tipo para logging ('stock_update', 'status_update', 'single_test')
     * @param int|null $storeId ID en BD local si se conoce
     * @return array{
     *   success: bool,
     *   feed_id: string|null,
     *   raw_response: array<string, mixed>|string,
     *   error: string|null,
     *   http_code: int
     * }
     */
    public function dispatchFeed(
        array $account,
        string $xmlPayload,
        string $feedType = 'stock_update',
        ?int $storeId = null
    ): array {
        $signedUrl = $this->client->buildSignedUrl(
            'ProductUpdate',
            [],
            $account['user_id'],
            $account['api_key']
        );

        $lastError    = '';
        $lastHttpCode = 0;
        $responseBody = '';

        for ($attempt = 1; $attempt <= self::MAX_RETRIES; $attempt++) {
            $ch = curl_init();

            curl_setopt_array($ch, [
                CURLOPT_URL            => $signedUrl,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $xmlPayload,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
                CURLOPT_TIMEOUT        => self::REQUEST_TIMEOUT,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/xml; charset=utf-8',
                    'Accept: application/json',
                    'User-Agent: FalabellaUnifiedCatalog/FeedDispatcher',
                ],
            ]);

            $responseBody = (string) curl_exec($ch);
            $httpCode     = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr      = curl_error($ch);
            curl_close($ch);

            $lastHttpCode = $httpCode;

            if ($responseBody === '' && $curlErr !== '') {
                $lastError = "cURL error (intento {$attempt}): {$curlErr}";
                usleep(self::RETRY_DELAY_US * $attempt);
                continue;
            }

            // Si es 5xx, reintentar
            if ($httpCode >= 500) {
                $lastError = "HTTP {$httpCode} en intento {$attempt}";
                usleep(self::RETRY_DELAY_US * $attempt);
                continue;
            }

            break;
        }

        // Parsear respuesta
        $parsed = json_decode($responseBody, true);
        $feedId = null;
        $success = false;
        $errorMessage = null;

        if (is_array($parsed)) {
            // Estructura esperada de Falabella SC:
            // SuccessResponse > Body > Feed (UUID o string)
            if (isset($parsed['SuccessResponse']['Body']['Feed'])) {
                $feedId = (string) $parsed['SuccessResponse']['Body']['Feed'];
                $success = true;
            } elseif (isset($parsed['SuccessResponse']['Head']['RequestId'])) {
                // Algunas respuestas devuelven RequestId
                $feedId = (string) ($parsed['SuccessResponse']['Head']['RequestId'] ?? '');
                $success = true;
            } elseif (isset($parsed['ErrorResponse'])) {
                $err = $parsed['ErrorResponse']['Head']['ErrorMessage']
                    ?? $parsed['ErrorResponse']['Body']['Errors']['Error']['Message']
                    ?? json_encode($parsed['ErrorResponse']);
                $errorMessage = "Error de Falabella: {$err}";
            }
        } else {
            // Si vino en XML en vez de JSON
            if (str_contains($responseBody, '<Feed>')) {
                if (preg_match('/<Feed>(.*?)<\/Feed>/i', $responseBody, $m)) {
                    $feedId = trim($m[1]);
                    $success = true;
                }
            } elseif (str_contains($responseBody, '<ErrorMessage>')) {
                if (preg_match('/<ErrorMessage>(.*?)<\/ErrorMessage>/i', $responseBody, $m)) {
                    $errorMessage = "Error de Falabella (XML): " . trim($m[1]);
                }
            }
        }

        if (!$success && $errorMessage === null) {
            $errorMessage = $lastError ?: "HTTP {$lastHttpCode}: " . substr($responseBody, 0, 300);
        }

        // Registrar en BD si hay conexión y store_id
        if ($feedId !== null) {
            $this->logFeed($account, $feedId, $feedType, $xmlPayload, $responseBody, $storeId);
        }

        return [
            'success'      => $success,
            'feed_id'      => $feedId,
            'raw_response' => $parsed ?: $responseBody,
            'error'        => $errorMessage,
            'http_code'    => $lastHttpCode,
        ];
    }

    /**
     * Consulta el estado de un feed enviado a Falabella.
     *
     * @param array<string, string> $account
     * @param string $feedId
     * @return array<string, mixed>
     */
    public function getFeedStatus(array $account, string $feedId): array
    {
        $signedUrl = $this->client->buildSignedUrl(
            'FeedStatus',
            ['FeedID' => $feedId],
            $account['user_id'],
            $account['api_key']
        );

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $signedUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT        => self::REQUEST_TIMEOUT,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        ]);

        $body = (string) curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $parsed = json_decode($body, true);
        return [
            'http_code' => $httpCode,
            'data'      => is_array($parsed) ? $parsed : ['raw' => $body],
        ];
    }

    /**
     * Consulta el XML original de uno o más feeds usando GetFeedRawInput.
     *
     * El contenido File se decodifica únicamente para el diagnóstico interno.
     *
     * @param array<string, string> $account
     * @param array<int, string> $feedIds
     * @return array<string, mixed>
     */
    public function getFeedRawInput(array $account, array $feedIds): array
    {
        $feedIds = array_values(array_filter(array_map(
            static fn (mixed $feedId): string => trim((string) $feedId),
            $feedIds
        ), static fn (string $feedId): bool => $feedId !== ''));

        $signedUrl = $this->client->buildSignedUrl(
            'GetFeedRawInput',
            ['FeedIdList' => $feedIds],
            $account['user_id'],
            $account['api_key']
        );

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $signedUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT        => self::REQUEST_TIMEOUT,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        ]);

        $body = (string) curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $parsed = json_decode($body, true);
        $payload = is_array($parsed) ? $parsed : ['raw' => $body];
        $rawFeeds = $payload['SuccessResponse']['Body']['FeedRawInput']
            ?? $payload['SuccessResponse']['Body']['Feed']
            ?? $payload['SuccessResponse']['Body']['FeedList']['Feed']
            ?? $payload['SuccessResponse']['Body']['Feeds']['Feed']
            ?? $payload['Body']['FeedRawInput']
            ?? $payload['Body']['Feed']
            ?? $payload['Body']['FeedList']['Feed']
            ?? $payload['Body']['Feeds']['Feed']
            ?? [];

        if (is_array($rawFeeds) && (array_key_exists('Feed', $rawFeeds) || array_key_exists('feed_id', $rawFeeds))) {
            $rawFeeds = [$rawFeeds];
        } elseif (!is_array($rawFeeds)) {
            $rawFeeds = [$rawFeeds];
        }

        $rawInputs = [];
        foreach ($rawFeeds as $rawFeed) {
            if (!is_array($rawFeed)) {
                continue;
            }

            $encodedFile = (string) ($rawFeed['File'] ?? $rawFeed['file'] ?? '');
            $decodedFile = base64_decode($encodedFile, true);
            $rawInputs[] = [
                'feed_id' => (string) ($rawFeed['Feed'] ?? $rawFeed['feed_id'] ?? $rawFeed['FeedId'] ?? ''),
                'raw_input_file' => (string) ($rawFeed['RawInputFile'] ?? $rawFeed['raw_input_file'] ?? ''),
                'mime_type' => (string) ($rawFeed['MimeType'] ?? $rawFeed['mime_type'] ?? ''),
                'xml' => $decodedFile === false ? '' : $decodedFile,
            ];
        }

        return [
            'http_code' => $httpCode,
            'data' => $payload,
            'raw_inputs' => $rawInputs,
        ];
    }

    /**
     * Consulta la lista de feeds recientes de una cuenta usando Action=FeedList.
     *
     * @param array<string, string> $account
     * @return array{http_code:int, feeds:array<int, array<string,mixed>>, error:string|null, raw_response:array<string,mixed>|string}
     */
    public function getFeedList(array $account): array
    {
        $signedUrl = $this->client->buildSignedUrl(
            'FeedList',
            [],
            $account['user_id'],
            $account['api_key']
        );

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $signedUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT        => self::REQUEST_TIMEOUT,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        ]);

        $body = (string) curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $parsed = json_decode($body, true);
        $payload = is_array($parsed) ? $parsed : ['raw' => $body];
        $error = $this->extractFalabellaError($payload, $body);

        $rawFeeds = [];
        if (isset($payload['SuccessResponse']['Body']['Feed'])) {
            $rawFeeds = $payload['SuccessResponse']['Body']['Feed'];
        } elseif (isset($payload['SuccessResponse']['Body']['FeedList']['Feed'])) {
            $rawFeeds = $payload['SuccessResponse']['Body']['FeedList']['Feed'];
        } elseif (isset($payload['Body']['Feed'])) {
            $rawFeeds = $payload['Body']['Feed'];
        } elseif (isset($payload['Body']['FeedList']['Feed'])) {
            $rawFeeds = $payload['Body']['FeedList']['Feed'];
        } elseif (isset($payload['SuccessResponse']['Body']['Feeds']['Feed'])) {
            $rawFeeds = $payload['SuccessResponse']['Body']['Feeds']['Feed'];
        }

        if (!is_array($rawFeeds)) {
            $rawFeeds = $rawFeeds === null ? [] : [$rawFeeds];
        }

        $feeds = [];
        foreach ($rawFeeds as $feed) {
            if (!is_array($feed)) {
                continue;
            }
            $feeds[] = $this->normalizeFeedEntry($feed);
        }

        usort($feeds, function (array $a, array $b): int {
            $aTs = $this->dateToTimestamp((string) ($a['updated_date'] ?? $a['creation_date'] ?? '1970-01-01'));
            $bTs = $this->dateToTimestamp((string) ($b['updated_date'] ?? $b['creation_date'] ?? '1970-01-01'));
            return $bTs <=> $aTs;
        });

        return [
            'http_code' => $httpCode,
            'feeds'     => $feeds,
            'error'     => $error,
            'raw_response' => $payload,
        ];
    }

    /**
     * Consulta el detalle normalizado de un feed concreto usando FeedStatus.
     *
     * @param array<string, string> $account
     * @param string $feedId
     * @return array<string, mixed>
     */
    public function getFeedDetail(array $account, string $feedId): array
    {
        $status = $this->getFeedStatus($account, $feedId);
        $payload = is_array($status['data']) ? $status['data'] : [];
        $error = $this->extractFalabellaError($payload, (string) ($payload['raw'] ?? ''));

        if (isset($payload['ErrorResponse'])) {
            return [
                'success' => false,
                'store' => null,
                'feed_id' => $feedId,
                'http_code' => (int) ($status['http_code'] ?? 0),
                'error' => $error,
            ];
        }

        $feedData = $payload['SuccessResponse']['Body']['FeedDetail']
            ?? $payload['SuccessResponse']['Body']['Feed']
            ?? $payload['Body']['FeedDetail']
            ?? $payload['Body']['Feed']
            ?? null;

        if (!is_array($feedData)) {
            return [
                'success' => false,
                'store' => null,
                'feed_id' => $feedId,
                'http_code' => (int) ($status['http_code'] ?? 0),
                'error' => $error ?: 'No se encontró el detalle del feed.',
            ];
        }

        $feed = $this->normalizeFeedEntry($feedData);
        $feed['feed_id'] = (string) ($feed['feed_id'] !== '' ? $feed['feed_id'] : $feedId);

        return [
            'success' => true,
            'store' => null,
            'feed_id' => $feed['feed_id'],
            'http_code' => (int) ($status['http_code'] ?? 0),
            'feed' => $feed,
            'error' => $error,
        ];
    }

    /**
     * Normaliza un feed recibido desde Falabella a un formato simple y estable.
     *
     * @param array<string, mixed> $feed
     * @return array<string, mixed>
     */
    private function normalizeFeedEntry(array $feed): array
    {
        $normalized = [
            'feed_id' => (string) ($feed['Feed'] ?? $feed['feed_id'] ?? $feed['id'] ?? ''),
            'status' => (string) ($feed['Status'] ?? $feed['status'] ?? ''),
            'action' => (string) ($feed['Action'] ?? $feed['action'] ?? ''),
            'creation_date' => $this->normalizeDate((string) ($feed['CreationDate'] ?? $feed['creation_date'] ?? '')),
            'updated_date' => $this->normalizeDate((string) ($feed['UpdatedDate'] ?? $feed['updated_date'] ?? '')),
            'source' => (string) ($feed['Source'] ?? $feed['source'] ?? 'api'),
            'total_records' => $this->coerceInt($feed['TotalRecords'] ?? $feed['total_records'] ?? 0),
            'processed_records' => $this->coerceInt($feed['ProcessedRecords'] ?? $feed['processed_records'] ?? 0),
            'failed_records' => $this->coerceInt($feed['FailedRecords'] ?? $feed['failed_records'] ?? 0),
        ];

        $errors = $this->extractFeedErrors($feed);
        if ($errors !== []) {
            $normalized['errors'] = $errors;
        }

        return $normalized;
    }

    private function extractFalabellaError(array $payload, string $fallbackBody = ''): ?string
    {
        if (isset($payload['ErrorResponse'])) {
            $errorNode = $payload['ErrorResponse'];
            if (isset($errorNode['Head']['ErrorMessage'])) {
                return (string) $errorNode['Head']['ErrorMessage'];
            }
            if (isset($errorNode['Body']['Errors']['Error']['Message'])) {
                return (string) $errorNode['Body']['Errors']['Error']['Message'];
            }
            if (isset($errorNode['Body']['Error']['Message'])) {
                return (string) $errorNode['Body']['Error']['Message'];
            }
            return 'Error de Falabella: ' . json_encode($errorNode, JSON_UNESCAPED_UNICODE);
        }

        if (isset($payload['SuccessResponse']['Body']['Error'])) {
            $errorText = $payload['SuccessResponse']['Body']['Error'];
            if (is_string($errorText) && trim($errorText) !== '') {
                return trim($errorText);
            }
        }

        if (trim($fallbackBody) !== '' && str_contains($fallbackBody, '<ErrorMessage>')) {
            if (preg_match('/<ErrorMessage>(.*?)<\/ErrorMessage>/is', $fallbackBody, $matches)) {
                return trim($matches[1]);
            }
        }

        return null;
    }

    /**
     * Extrae errores de un feed específico sin exponer archivos CSV o contenidos sensibles.
     *
     * @param array<string, mixed> $feed
     * @return array<int, string>
     */
    private function extractFeedErrors(array $feed): array
    {
        $errors = [];
        $candidates = [];

        foreach (['FeedErrors', 'feed_errors', 'FailureReports', 'failure_reports', 'Errors', 'errors'] as $key) {
            if (array_key_exists($key, $feed)) {
                $candidates[] = $feed[$key];
            }
        }

        foreach ($candidates as $candidate) {
            if ($candidate === null) {
                continue;
            }

            if (is_string($candidate)) {
                $candidate = trim($candidate);
                if ($candidate !== '' && !str_starts_with($candidate, 'data:') && !str_contains($candidate, 'base64')) {
                    $errors[] = $candidate;
                }
                continue;
            }

            if (!is_array($candidate)) {
                continue;
            }

            $this->collectErrorStrings($candidate, $errors);
        }

        $errors = array_values(array_unique(array_map('trim', $errors)));
        return array_values(array_filter($errors, static fn (string $value): bool => $value !== ''));
    }

    private function collectErrorStrings(array $node, array &$errors): void
    {
        foreach ($node as $key => $value) {
            $lowerKey = strtolower((string) $key);
            if (in_array($lowerKey, ['file', 'mimetype', 'mime_type'], true)) {
                continue;
            }

            if (is_array($value)) {
                $this->collectErrorStrings($value, $errors);
                continue;
            }

            if (is_string($value)) {
                $value = trim($value);
                if ($value !== '' && !str_starts_with($value, 'data:') && !str_contains($value, 'base64')) {
                    $errors[] = $value;
                }
            }
        }
    }

    private function normalizeDate(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        $candidate = str_replace('T', ' ', $value);
        return str_replace('Z', '', $candidate);
    }

    private function coerceInt(mixed $value): int
    {
        if (is_numeric($value)) {
            return (int) $value;
        }

        return 0;
    }

    private function dateToTimestamp(string $value): int
    {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }

        $ts = strtotime($value);
        return $ts === false ? 0 : (int) $ts;
    }

    // ── 3. Envíos en Lotes (Batching) ────────────────────────────────────────

    /**
     * Envía stock en lotes para evitar sobrepasar límites de payload.
     *
     * @param array<string, string> $account
     * @param array<int, array{seller_sku: string, quantity: int}> $items
     * @param int $batchSize
     * @param int|null $storeId
     * @return array{
     *   total_items: int,
     *   batches_sent: int,
     *   feed_ids: array<int, string>,
     *   errors: array<int, string>
     * }
     */
    public function dispatchBatchedStockFeed(
        array $account,
        array $items,
        int $batchSize = self::DEFAULT_BATCH,
        ?int $storeId = null
    ): array {
        $chunks = array_chunk($items, max(1, $batchSize));
        $feedIds = [];
        $errors = [];

        foreach ($chunks as $idx => $chunk) {
            $xml = $this->buildStockFeedXml($chunk);
            $res = $this->dispatchFeed($account, $xml, 'stock_update', $storeId);

            if ($res['success'] && $res['feed_id']) {
                $feedIds[] = $res['feed_id'];
            } else {
                $errors[] = "Lote " . ($idx + 1) . ": " . ($res['error'] ?? 'Error desconocido');
            }
        }

        return [
            'total_items'  => count($items),
            'batches_sent' => count($chunks),
            'feed_ids'     => $feedIds,
            'errors'       => $errors,
        ];
    }

    /**
     * Envía cambio de estado en lotes.
     *
     * @param array<string, string> $account
     * @param array<int, string|array{seller_sku: string}> $items
     * @param string $status
     * @param bool $setZeroStock
     * @param int $batchSize
     * @param int|null $storeId
     * @return array{
     *   total_items: int,
     *   batches_sent: int,
     *   feed_ids: array<int, string>,
     *   errors: array<int, string>
     * }
     */
    public function dispatchBatchedStatusFeed(
        array $account,
        array $items,
        string $status = 'active',
        bool $setZeroStock = false,
        int $batchSize = self::DEFAULT_BATCH,
        ?int $storeId = null,
        ?int $customStock = null
    ): array {
        $chunks = array_chunk($items, max(1, $batchSize));
        $feedIds = [];
        $errors = [];

        foreach ($chunks as $idx => $chunk) {
            $xml = $this->buildStatusFeedXml($chunk, $status, $setZeroStock, 'facl', $customStock);
            $res = $this->dispatchFeed($account, $xml, 'status_update', $storeId);

            if ($res['success'] && $res['feed_id']) {
                $feedIds[] = $res['feed_id'];
            } else {
                $errors[] = "Lote " . ($idx + 1) . ": " . ($res['error'] ?? 'Error desconocido');
            }
        }

        return [
            'total_items'  => count($items),
            'batches_sent' => count($chunks),
            'feed_ids'     => $feedIds,
            'errors'       => $errors,
        ];
    }

    // ── 4. Logging en MySQL ──────────────────────────────────────────────────

    private function logFeed(
        array $account,
        string $feedId,
        string $feedType,
        string $xmlPayload,
        string $rawResponse,
        ?int $storeId = null
    ): void {
        try {
            $db = Database::getInstance();

            if ($storeId === null) {
                $store = $db->fetchOne(
                    'SELECT id FROM stores WHERE user_id = :user_id',
                    [':user_id' => $account['user_id']]
                );
                if ($store) {
                    $storeId = (int) $store['id'];
                }
            }

            if ($storeId !== null) {
                $totalItems = substr_count($xmlPayload, '<SellerSku>');

                $db->query(
                    'INSERT INTO feed_logs (store_id, feed_id, feed_type, total_items, status, payload_xml, response_raw)
                     VALUES (:store_id, :feed_id, :feed_type, :total_items, :status, :payload_xml, :response_raw)',
                    [
                        ':store_id'     => $storeId,
                        ':feed_id'      => $feedId,
                        ':feed_type'    => $feedType,
                        ':total_items'  => $totalItems,
                        ':status'       => 'Queued',
                        ':payload_xml'  => $xmlPayload,
                        ':response_raw' => $rawResponse,
                    ]
                );
            }
        } catch (Throwable $e) {
            error_log('[FalabellaFeedService] Error guardando log: ' . $e->getMessage());
        }
    }
}
