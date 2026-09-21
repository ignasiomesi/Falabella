<?php

declare(strict_types=1);

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

$stores = [];
$orders = [];
$error = 'No se pudo consultar GetOrders en Falabella.';

try {
    require_once dirname(__DIR__, 3) . '/config/config.php';
    require_once dirname(__DIR__, 3) . '/src/FalabellaClient.php';

    $accounts = FALABELLA_ACCOUNTS;

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        http_response_code(405);
        header('Allow: GET');
        $error = 'Metodo no permitido. Usa GET.';
        throw new RuntimeException();
    }

    if (!is_array($accounts) || $accounts === []) {
        http_response_code(500);
        $error = 'No hay cuentas de Falabella configuradas.';
        throw new RuntimeException();
    }

    // Observado en v2: Orders = [{Order: {...}}, ...]. Tambien admite
    // Order unico, Order como lista y contenedores vacios.
    $normalize = static function (mixed $node) use (&$normalize): array {
        if ($node === null || $node === '' || $node === []) {
            return [];
        }
        if (!is_array($node)) {
            throw new RuntimeException();
        }
        if (array_is_list($node)) {
            $orders = [];
            foreach ($node as $item) {
                array_push($orders, ...$normalize($item));
            }
            return $orders;
        }
        if (array_key_exists('Order', $node)) {
            return $normalize($node['Order']);
        }
        if (!isset($node['OrderId']) || !is_scalar($node['OrderId'])) {
            throw new RuntimeException();
        }

        // Lista explicita de campos de negocio: nunca reenviar cabeceras,
        // URLs firmadas, credenciales ni mensajes crudos de la API.
        $order = [];
        foreach (['OrderId', 'OrderNumber', 'PaymentMethod', 'Price', 'CreatedAt',
            'UpdatedAt', 'ItemsCount', 'PromisedShippingTime', 'OperatorCode',
            'ShippingType', 'GrandTotal', 'ProductTotal', 'TaxAmount',
            'ShippingFeeTotal', 'ShippingTax', 'Status'] as $field) {
            if (array_key_exists($field, $node) && (is_scalar($node[$field]) || $node[$field] === null)) {
                $order[$field] = $node[$field];
            }
        }
        if (array_key_exists('Statuses', $node)) {
            $statuses = $node['Statuses'];
            if ($statuses === null || $statuses === '') {
                $statuses = [];
            }
            if (!is_array($statuses)) {
                throw new RuntimeException();
            }
            if (!array_is_list($statuses)) {
                $statuses = [$statuses];
            }
            $order['Statuses'] = [];
            foreach ($statuses as $status) {
                if (!is_array($status) || !isset($status['Status']) || !is_string($status['Status'])) {
                    throw new RuntimeException();
                }
                $order['Statuses'][] = ['Status' => $status['Status']];
            }
        }
        return [$order];
    };

    $client = new FalabellaClient();
    $successfulStores = 0;
    foreach ($accounts as $index => $account) {
        $store = is_array($account) ? (string) ($account['name'] ?? '') : '';
        if ($store === '') {
            $store = 'Cuenta ' . (string) $index;
        }
        $storeError = 'No se pudo consultar GetOrders en Falabella.';
        $uniqueOrders = [];
        $totalReported = null;
        $pagesFetched = 0;
        $offset = 0;
        $storeSuccess = false;
        try {
            if (!is_array($account) || empty($account['user_id']) || empty($account['api_key'])) {
                $storeError = 'La cuenta de Falabella no esta configurada.';
                throw new RuntimeException();
            }
            do {
                // Cada pagina reutiliza firma y transporte: V2, JSON, Limit=100.
                // Renovar el presupuesto por pagina; el bucle esta acotado por TotalCount.
                set_time_limit(240);
                $storeError = 'No se pudo consultar GetOrders en Falabella (Offset=' . $offset . ').';
                $response = $client->getOrders($account, $offset);
                if (array_key_exists('ErrorResponse', $response)) {
                    throw new RuntimeException();
                }
                $storeError = 'Estructura de respuesta de GetOrders no reconocida.';
                $success = $response['SuccessResponse'] ?? null;
                if (!is_array($success) || !array_key_exists('Body', $success)) {
                    throw new RuntimeException();
                }
                $reported = $success['Head']['TotalCount'] ?? null;
                $validatedTotal = (is_int($reported) || is_string($reported))
                    ? filter_var($reported, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) : false;
                if ($validatedTotal === false) {
                    $storeError = 'TotalCount ausente o invalido; no se puede completar la paginacion.';
                    throw new RuntimeException();
                }
                if ($totalReported !== null && $totalReported !== $validatedTotal) {
                    $storeError = 'TotalCount cambio durante la consulta. Actualiza para obtener una carga consistente.';
                    throw new RuntimeException();
                }
                $totalReported = $validatedTotal;
                $body = $success['Body'];
                if ($body === null || $body === '' || $body === []) {
                    $raw = [];
                } elseif (is_array($body) && array_key_exists('Orders', $body)) {
                    $raw = $body['Orders'];
                } else {
                    throw new RuntimeException();
                }
                $storeOrders = $normalize($raw);
                $previousCount = count($uniqueOrders);
                foreach ($storeOrders as $order) {
                    $uniqueOrders[(string) $order['OrderId']] = ['store' => $store] + $order;
                }
                $pagesFetched++;
                if (count($uniqueOrders) === $previousCount && $offset < $totalReported) {
                    $storeError = 'Pagina vacia o repetida antes de completar TotalCount (Offset=' . $offset . ').';
                    throw new RuntimeException();
                }
                $offset += 100;
            } while ($offset < $totalReported);
            if (count($uniqueOrders) !== $totalReported) {
                $storeError = 'La cantidad de ordenes unicas no coincide con TotalCount. Actualiza para reintentar.';
                throw new RuntimeException();
            }
            $storeSuccess = true;
            $successfulStores++;
        } catch (Throwable $exception) {
            // No reenviar mensajes de excepciones: pueden contener datos sensibles.
        }
        // Conservar las paginas validas aunque una pagina posterior falle.
        array_push($orders, ...array_values($uniqueOrders));
        $stores[$store] = [
            'success' => $storeSuccess,
            'count' => count($uniqueOrders),
            'total_count_reported' => $totalReported,
            'fetched_count' => count($uniqueOrders),
            'pages_fetched' => $pagesFetched,
        ];
        if (!$storeSuccess) {
            $stores[$store]['error'] = $storeError;
        }
    }

    // Fechas ausentes o invalidas quedan al final; no se inventan fechas.
    $createdAt = static function (array $order): int {
        $value = $order['CreatedAt'] ?? null;
        if (!is_string($value) || trim($value) === '') {
            return PHP_INT_MIN;
        }
        return strtotime($value) ?: PHP_INT_MIN;
    };
    usort($orders, static fn (array $a, array $b): int => $createdAt($b) <=> $createdAt($a));
    $hasResults = $successfulStores > 0 || $orders !== [];
    if (!$hasResults) {
        http_response_code(502);
    }
    echo json_encode([
        'success' => $hasResults,
        'count' => count($orders),
        'stores' => (object) $stores,
        'orders' => $orders,
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    if (http_response_code() < 400) {
        http_response_code(502);
    }
    echo json_encode([
        'success' => false,
        'count' => 0,
        'stores' => (object) $stores,
        'orders' => [],
        'error' => $error,
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}
