<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/config/config.php';
require_once dirname(__DIR__, 3) . '/src/FalabellaFeedService.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'message' => 'Método no permitido. Usa GET o POST.',
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

$input = array_merge($_GET, $_POST);
if (isset($_SERVER['CONTENT_TYPE']) && str_contains($_SERVER['CONTENT_TYPE'], 'application/json')) {
    $raw = file_get_contents('php://input');
    if ($raw !== false && trim($raw) !== '') {
        $json = json_decode($raw, true);
        if (is_array($json)) {
            $input = array_merge($input, $json);
        }
    }
}

$storeName = trim((string) ($input['store'] ?? ''));
$feedId = trim((string) ($input['feed_id'] ?? ''));

if ($storeName === '' || $feedId === '') {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Faltan parámetros: store y feed_id.',
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

$account = null;
foreach (FALABELLA_ACCOUNTS as $item) {
    if (strcasecmp((string) $item['name'], $storeName) === 0) {
        $account = $item;
        break;
    }
}

if ($account === null) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'La tienda indicada no está configurada en el backend.',
        'store' => $storeName,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

$service = new FalabellaFeedService();
$result = $service->getFeedDetail($account, $feedId);

if (($result['success'] ?? false) !== true) {
    http_response_code((int) ($result['http_code'] ?? 500));
    echo json_encode([
        'success' => false,
        'store' => $storeName,
        'feed_id' => $feedId,
        'message' => $result['error'] ?? 'No se pudo consultar el detalle del feed.',
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    exit;
}

$feed = $result['feed'] ?? [];
$normalized = [
    'success' => true,
    'store' => $storeName,
    'feed_id' => (string) ($feed['feed_id'] ?? $feedId),
    'status' => (string) ($feed['status'] ?? ''),
    'action' => (string) ($feed['action'] ?? ''),
    'creation_date' => (string) ($feed['creation_date'] ?? ''),
    'updated_date' => (string) ($feed['updated_date'] ?? ''),
    'total_records' => (int) ($feed['total_records'] ?? 0),
    'processed_records' => (int) ($feed['processed_records'] ?? 0),
    'failed_records' => (int) ($feed['failed_records'] ?? 0),
];

if (isset($feed['errors']) && is_array($feed['errors']) && $feed['errors'] !== []) {
    $normalized['errors'] = $feed['errors'];
}

http_response_code(200);
echo json_encode($normalized, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
