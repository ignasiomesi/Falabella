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

$service = new FalabellaFeedService();
$results = [
    'success' => true,
    'feeds' => [],
    'stores' => [],
];

foreach (FALABELLA_ACCOUNTS as $idx => $account) {
    $storeName = (string) ($account['name'] ?? '');
    $storeMeta = [
        'name' => $storeName,
        'index' => $idx,
        'status' => 'ok',
        'error' => null,
    ];

    if ($storeName === '') {
        $storeMeta['status'] = 'error';
        $storeMeta['error'] = 'Cuenta sin nombre configurado.';
        $results['stores'][$storeName ?: "store_{$idx}"] = $storeMeta;
        $results['success'] = false;
        continue;
    }

    try {
        $response = $service->getFeedList($account);
        $feeds = is_array($response['feeds'] ?? null) ? $response['feeds'] : [];
        foreach ($feeds as $feed) {
            $feed['store'] = $storeName;
            $results['feeds'][] = $feed;
        }

        $storeMeta['feed_count'] = count($feeds);
        $storeMeta['last_http_code'] = (int) ($response['http_code'] ?? 0);
        if (($response['error'] ?? null) !== null) {
            $storeMeta['status'] = 'error';
            $storeMeta['error'] = (string) $response['error'];
            $results['success'] = false;
        }
    } catch (Throwable $e) {
        $storeMeta['status'] = 'error';
        $storeMeta['error'] = $e->getMessage();
        $results['success'] = false;
    }

    $results['stores'][$storeName] = $storeMeta;
}

usort($results['feeds'], function (array $a, array $b): int {
    $aTs = strtotime((string) ($a['updated_date'] ?? $a['creation_date'] ?? '1970-01-01')) ?: 0;
    $bTs = strtotime((string) ($b['updated_date'] ?? $b['creation_date'] ?? '1970-01-01')) ?: 0;
    return $bTs <=> $aTs;
});

foreach ($results['feeds'] as &$feed) {
    $feed = array_intersect_key($feed, array_flip([
        'store',
        'feed_id',
        'status',
        'action',
        'creation_date',
        'updated_date',
        'source',
        'total_records',
        'processed_records',
        'failed_records',
        'errors',
    ]));
}
unset($feed);

http_response_code(200);
echo json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
