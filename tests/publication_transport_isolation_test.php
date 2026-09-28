<?php
declare(strict_types=1);
require_once __DIR__.'/publication_test_bootstrap.php';
require_once __DIR__.'/../src/FalabellaFeedService.php';
$service=new class extends FalabellaFeedService {
    public function attempt(?string $xml):array { return parent::publicationRequest('https://example.invalid', $xml); }
};
$checks=0;
foreach (['<Request/>',null] as $body) {
    try { $service->attempt($body); throw new RuntimeException('Transport escaped test isolation'); }
    catch (LogicException $e) { $checks++; }
}
echo "$checks comprobaciones de aislamiento: transporte real bloqueado antes de cURL.\n";
