<?php
declare(strict_types=1);
require_once __DIR__.'/publication_test_bootstrap.php';
// Isolated configuration test. Does not load .env or change the process environment.
$mockEnvironment=[];
function env(string $key,mixed $default=null):mixed {
    global $mockEnvironment;
    if ($key==='PUBLICATION_LIVE_ENABLED') throw new RuntimeException('Production must not read the obsolete flag');
    return $mockEnvironment[$key]??$default;
}
$checks=0;
foreach ([null,'false','true','TRUE','1',' true ','',true] as $value) {
    $mockEnvironment=$value===null?[]:['PUBLICATION_LIVE_ENABLED'=>$value];
    $configuration=require __DIR__.'/../config/publication.php';
    if (array_key_exists('live_enabled',$configuration)) throw new RuntimeException('Legacy flag must not be read');
    $checks++;
}
echo $checks.' comprobaciones de configuración correctas. Entorno íntegramente simulado.'.PHP_EOL;
