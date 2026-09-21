<?php

declare(strict_types=1);

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

$store = '';
$error = 'No se pudo consultar GetOrders en Falabella.';

try {
    require_once dirname(__DIR__, 3) . '/config/config.php';
    require_once dirname(__DIR__, 3) . '/src/FalabellaClient.php';

    $accounts = FALABELLA_ACCOUNTS;
    $account = is_array($accounts) ? reset($accounts) : false;
    $store = is_array($account) ? (string) ($account['name'] ?? '') : '';

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        http_response_code(405);
        header('Allow: GET');
        $error = 'Metodo no permitido. Usa GET.';
        throw new RuntimeException();
    }

    if (!is_array($account) || empty($account['user_id']) || empty($account['api_key'])) {
        http_response_code(500);
        $error = 'La primera cuenta de Falabella no esta configurada.';
        throw new RuntimeException();
    }

    $response = (new FalabellaClient())->getOrders($account);
    if (array_key_exists('ErrorResponse', $response)) {
        throw new RuntimeException();
    }

    $error = 'Estructura de respuesta de GetOrders no reconocida.';
    $success = $response['SuccessResponse'] ?? null;
    if (!is_array($success) || !array_key_exists('Body', $success)) {
        throw new RuntimeException();
    }
    $body = $success['Body'];
    if ($body === null || $body === '' || $body === []) {
        $raw = [];
    } elseif (is_array($body) && array_key_exists('Orders', $body)) {
        $raw = $body['Orders'];
    } else {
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
            'ShippingFeeTotal', 'ShippingTax'] as $field) {
            if (array_key_exists($field, $node) && (is_scalar($node[$field]) || $node[$field] === null)) {
                $order[$field] = $node[$field];
            }
        }
        return [$order];
    };
    $orders = $normalize($raw);
    echo json_encode([
        'success' => true,
        'store' => $store,
        'count' => count($orders),
        'orders' => $orders,
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    if (http_response_code() < 400) {
        http_response_code(502);
    }
    echo json_encode([
        'success' => false,
        'store' => $store,
        'error' => $error,
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}
