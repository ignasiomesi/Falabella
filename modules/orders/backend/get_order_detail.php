<?php

declare(strict_types=1);

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

$store = '';
$orderId = '';
$error = 'No se pudo consultar GetOrderItems en Falabella.';

try {
    require_once dirname(__DIR__, 3) . '/config/config.php';
    require_once dirname(__DIR__, 3) . '/src/FalabellaClient.php';

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        http_response_code(405);
        header('Allow: GET');
        $error = 'Metodo no permitido. Usa GET.';
        throw new RuntimeException();
    }

    // Solo se admiten estos dos parametros. Las credenciales son locales.
    if (array_diff(array_keys($_GET), ['store', 'order_id']) !== []) {
        http_response_code(400);
        $error = 'Solo se permiten los parametros store y order_id.';
        throw new RuntimeException();
    }
    $requestedStore = $_GET['store'] ?? null;
    $requestedId = $_GET['order_id'] ?? null;
    $account = null;
    if (is_string($requestedStore) && $requestedStore !== '') {
        foreach (FALABELLA_ACCOUNTS as $candidate) {
            if (is_array($candidate) && ($candidate['name'] ?? null) === $requestedStore) {
                $account = $candidate;
                $store = $candidate['name'];
                break;
            }
        }
    }
    if ($account === null) {
        http_response_code(400);
        $error = 'store debe coincidir exactamente con una tienda configurada.';
        throw new RuntimeException();
    }
    if (!is_string($requestedId) || strlen($requestedId) > 64
        || preg_match('/\A[1-9][0-9]*\z/', $requestedId) !== 1) {
        http_response_code(400);
        $error = 'order_id debe ser un identificador numerico positivo.';
        throw new RuntimeException();
    }
    $orderId = $requestedId;
    if (empty($account['user_id']) || empty($account['api_key'])) {
        http_response_code(500);
        $error = 'La cuenta de Falabella no esta configurada.';
        throw new RuntimeException();
    }

    $response = (new FalabellaClient())->getOrderItems($account, $orderId);
    if (array_key_exists('ErrorResponse', $response)) {
        throw new RuntimeException();
    }
    $error = 'Estructura de respuesta de GetOrderItems no reconocida.';
    $success = $response['SuccessResponse'] ?? null;
    if (!is_array($success) || !array_key_exists('Body', $success)) {
        throw new RuntimeException();
    }
    $body = $success['Body'];
    if ($body === null || $body === '' || $body === []) {
        $raw = [];
    } elseif (is_array($body) && array_key_exists('OrderItems', $body)) {
        $raw = $body['OrderItems'];
    } else {
        throw new RuntimeException();
    }

    // V1 observado: OrderItems.OrderItem es objeto para un solo producto.
    // Admitir tambien listas, envoltorios por item y contenedores vacios.
    $normalize = static function (mixed $node) use (&$normalize): array {
        if ($node === null || $node === '' || $node === []) {
            return [];
        }
        if (!is_array($node)) {
            throw new RuntimeException();
        }
        if (array_is_list($node)) {
            $items = [];
            foreach ($node as $entry) {
                array_push($items, ...$normalize($entry));
            }
            return $items;
        }
        if (array_key_exists('OrderItem', $node)) {
            return $normalize($node['OrderItem']);
        }
        if (!isset($node['OrderItemId']) || !is_scalar($node['OrderItemId'])) {
            throw new RuntimeException();
        }
        // Solo campos de negocio observados; sin valores predeterminados.
        $item = [];
        foreach (['OrderItemId', 'ShopId', 'OrderId', 'Name', 'Sku', 'ShopSku',
            'Variation', 'ItemPrice', 'PaidPrice', 'Currency', 'ShippingType',
            'Status', 'ShipmentProvider', 'DeliveryMethod', 'PromisedShippingTime',
            'CreatedAt', 'UpdatedAt', 'ReturnStatus', 'TaxAmount', 'ShippingAmount'] as $field) {
            if (array_key_exists($field, $node) && (is_scalar($node[$field]) || $node[$field] === null)) {
                $item[$field] = $node[$field];
            }
        }
        return [$item];
    };
    $items = $normalize($raw);
    echo json_encode([
        'success' => true,
        'store' => $store,
        'order_id' => $orderId,
        'count' => count($items),
        'items' => $items,
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    if (http_response_code() < 400) {
        http_response_code(502);
    }
    // Nunca devolver mensajes crudos, URLs firmadas ni el payload de error.
    echo json_encode([
        'success' => false,
        'store' => $store,
        'order_id' => $orderId,
        'error' => $error,
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}
