<?php
declare(strict_types=1);
require_once __DIR__.'/publication_test_bootstrap.php';
require_once __DIR__.'/../src/PublicationPublisher.php';
require_once __DIR__.'/../src/FalabellaFeedService.php';
$checks=0;
function liveCheck(bool $ok,string $label):void { global $checks; if (!$ok) throw new RuntimeException($label); $checks++; echo 'OK: '.$label.PHP_EOL; }
function liveReject(callable $fn,string $label):string {
    try {$fn();} catch (InvalidArgumentException|RuntimeException $e) {liveCheck(true,$label);return $e->getMessage();}
    throw new RuntimeException('Expected rejection: '.$label);
}
// Overridden transport is the only path to either API in this suite. No socket is opened.
$feeds=new class('https://example.invalid/?','9.9') extends FalabellaFeedService {
    public array $calls=[];
    public array $response=[];
    public bool $fail=false;
    protected function publicationRequest(string $url,?string $xml):array {
        parse_str(parse_url($url,PHP_URL_QUERY),$query);
        $this->calls[]=['query'=>$query,'xml'=>$xml];
        if ($this->fail) throw new RuntimeException('https://private.invalid/?Signature=secret-signature');
        return $this->response;
    }
};
$client=new class {
    public string $mode='disponible';
    public int $reads=0;
    public function getCategoryTree(array $a):array { $this->reads++;return ['SuccessResponse'=>['Body'=>['Categories'=>['Category'=>['CategoryId'=>'1','Name'=>'Test','Children'=>[]]]]]]; }
    public function getCategoryAttributes(array $a,string $id):array {return ['SuccessResponse'=>['Body'=>['Attribute'=>['Name'=>'Name','FeedName'=>'Name','Options'=>[]]]]];}
    public function getPublicationProducts(array $a,array $skus,int $offset=0):array {
        if ($this->mode==='no_comprobado') throw new RuntimeException('secret');
        return ['SuccessResponse'=>['Body'=>['Products'=>['Product'=>$this->mode==='existente'?array_map(fn($s)=>['SellerSku'=>$s],$skus):[]]]]];
    }
    public function getPublicationDeletedProducts(array $a,int $offset=0):array {
        return ['SuccessResponse'=>['Body'=>['Products'=>['Product'=>$this->mode==='eliminado'?[['SellerSku'=>'NEW-SKU_DELETED_2026-09-22_12-00-00']]:[]]]]];
    }
};
$accounts=array_map(fn($s)=>['name'=>$s,'user_id'=>'test-user@example.invalid','api_key'=>'secret-test-key'],PublicationPreview::STORES);
$config=['status'=>'active','operators'=>array_fill_keys(PublicationPreview::STORES,'facl')];
$publisher=new PublicationPublisher($client,$feeds,$accounts,$config);
$id='12345678-1234-1234-1234-123456789abc';
$accepted=['http_code'=>200,'data'=>['SuccessResponse'=>['Head'=>['RequestId'=>$id,'RequestAction'=>'ProductCreate','Timestamp'=>'2026-09-24 12:00:00']]]];
$feeds->response=$accepted;
$tmp=tempnam(sys_get_temp_dir(),'live-publication-');
$csv="SellerSku,PrimaryCategory,Name,Description,Brand,Price,Stock,ConditionType,PackageLength,PackageWidth,PackageHeight,PackageWeight\nNEW-SKU,1,Test,Description,Brand,10,0,Nuevo,2.5,23,33,2.5\n";
file_put_contents($tmp,$csv);
$input=['store'=>'CrazyFamily','confirm'=>'PUBLICAR'];
$send=fn($params)=>$publisher->publish($tmp,'test.csv',$params);
try {
    foreach ([[],['store'=>['CrazyFamily','Abizi'],'confirm'=>'PUBLICAR'],['store'=>'Unknown','confirm'=>'PUBLICAR'],['store'=>'CrazyFamily']] as $bad) liveReject(fn()=>$send($bad),'Tienda/confirmación inválida rechazada');
    foreach (['xml','Action','OperatorCode','API_URL','UserID','api_key','Signature','Status','normalized_data','ready'] as $key) liveReject(fn()=>$send($input+[$key=>'untrusted']),'Campo frontend rechazado: '.$key);
    liveCheck(!$feeds->calls,'Entradas rechazadas nunca llegan a transporte');
    foreach (['existente','eliminado','no_comprobado'] as $mode) {
        $client->mode=$mode; liveReject(fn()=>$send($input),'Readiness bloqueada: '.$mode);
    }
    liveCheck(!$feeds->calls,'Readiness bloqueada no llama POST');
    $client->mode='disponible';
    file_put_contents($tmp,str_replace('NEW-SKU,1,Test,','NEW-SKU,1,,',$csv));
    liveReject(fn()=>$send($input),'Backend vuelve a validar contenido del archivo');
    file_put_contents($tmp,$csv);
    $result=$send($input);
    liveCheck(count($feeds->calls)===1 && $feeds->calls[0]['query']['Action']==='ProductCreate' && $feeds->calls[0]['query']['Version']==='1.0','POST simulado explícito ProductCreate v1.0');
    liveCheck($feeds->calls[0]['query']['UserID']===$accounts[0]['user_id'] && str_contains($feeds->calls[0]['xml'],'<PackageLength>2.5</PackageLength>'),'Cuenta backend y XML reconstruido');
    liveCheck($result['request_id']===$id && $result['status']==='recibido_pendiente' && $result['products_count']===1,'RequestId significa recibido pendiente');
    liveCheck(!str_contains(json_encode($result),'secret-test-key') && !str_contains(json_encode($result),'Signature'),'Respuesta sin credenciales ni firma');
    liveCheck($client->reads>=5,'La revalidación se ejecuta en cada intento autorizado');
    $feeds->response=['http_code'=>200,'data'=>['SuccessResponse'=>['Head'=>['RequestAction'=>'ProductCreate']]]];
    liveReject(fn()=>$send($input),'SuccessResponse sin RequestId no verificable');
    $feeds->response=['http_code'=>200,'data'=>['ErrorResponse'=>['Head'=>['ErrorMessage'=>'secret-test-key test-user@example.invalid https://api.invalid/?Signature=secret-signature Signature=abcdefsecret']]]];
    $message=liveReject(fn()=>$send($input),'ErrorResponse rechazado');
    liveCheck(!str_contains($message,'secret') && !str_contains($message,'test-user') && !str_contains($message,'https://'),'Errores sanitizados');
    $feeds->fail=true; $before=count($feeds->calls);
    $message=liveReject(fn()=>$send($input),'Fallo de transporte no verificable');
    liveCheck(count($feeds->calls)===$before+1 && !str_contains($message,'secret'),'No reintenta POST ni filtra error de transporte');
    $feeds->fail=false;
    liveReject(fn()=>$feeds->submitFeed($accounts[0],'ProductRemove','<Request/>','1.0'),'Allowlist rechaza ProductRemove');
    liveReject(fn()=>$feeds->submitFeed($accounts[0],'ProductUpdate','<Request/>','1.0'),'Nuevo método no convierte a Update');
    liveReject(fn()=>$feeds->submitFeed($accounts[0],'ProductCreate','<Request/>','2.0'),'Versión arbitraria rechazada');
    $statusInput=['store'=>'CrazyFamily','feed_id'=>$id];
    foreach (['Queued','Processing','Finished','Error','Canceled','Alien'] as $status) {
        $feed=['Feed'=>$id,'Action'=>'ProductCreate','Source'=>'api','Status'=>$status,'TotalRecords'=>'1','ProcessedRecords'=>'1','FailedRecords'=>'0','FeedErrors'=>[]];
        $feeds->response=['http_code'=>200,'data'=>['SuccessResponse'=>['Body'=>['FeedDetail'=>$feed]]]];
        $r=$publisher->feedStatus($statusInput);
        liveCheck($r['status']===($status==='Alien'?'estado_desconocido':$status) && $r['finished_without_errors']===($status==='Finished'),'FeedStatus '.$status);
    }
    $last=end($feeds->calls);
    liveCheck($last['xml']===null && $last['query']['Action']==='FeedStatus' && $last['query']['FeedID']===$id && $last['query']['Version']==='1.0','FeedStatus GET v1.0 usa FeedID');
    $feed['Status']='Finished'; $feed['FailedRecords']='1';
    $feeds->response=['http_code'=>200,'data'=>['SuccessResponse'=>['Body'=>['FeedDetail'=>$feed]]]];
    $r=$publisher->feedStatus($statusInput);
    liveCheck($r['has_errors'] && !$r['finished_without_errors'],'Finished con fallos no es éxito');
    $feed['FailedRecords']='0';$feed['FeedErrors']=['Error'=>['Message'=>'Dato inválido secret-test-key','SellerSku'=>'NEW-SKU']];
    $feeds->response['data']['SuccessResponse']['Body']['FeedDetail']=$feed;
    $r=$publisher->feedStatus($statusInput);
    liveCheck($r['has_errors'] && !$r['finished_without_errors'] && count($r['errors'])===2 && !str_contains(json_encode($r),'secret-test-key'),'FeedErrors prevalece sobre FailedRecords cero y se sanitiza');
    $feed['FeedErrors']=['File'=>'base64-private'];$feeds->response['data']['SuccessResponse']['Body']['FeedDetail']=$feed;
    $r=$publisher->feedStatus($statusInput);
    liveCheck($r['has_errors'] && !str_contains(json_encode($r),'base64-private'),'Errores no interpretables no se ocultan ni exponen archivos');
    unset($feed['FailedRecords']);$feed['FeedErrors']=[];$feeds->response['data']['SuccessResponse']['Body']['FeedDetail']=$feed;
    liveCheck(!$publisher->feedStatus($statusInput)['finished_without_errors'],'Contador ausente no se inventa como cero');
    $feed['Feed']='abcdefab-1234-1234-1234-123456789abc';$feeds->response['data']['SuccessResponse']['Body']['FeedDetail']=$feed;
    liveReject(fn()=>$publisher->feedStatus($statusInput),'FeedID de respuesta diferente rechazado');
    foreach (['','../test','https://api.invalid','1234'] as $bad) liveReject(fn()=>$publisher->feedStatus(['store'=>'CrazyFamily','feed_id'=>$bad]),'FeedID inválido rechazado');
    echo $checks.' comprobaciones de publicación controlada correctas. Transporte íntegramente simulado.'.PHP_EOL;
} finally {unlink($tmp);}
