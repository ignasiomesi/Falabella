<?php
declare(strict_types=1);
require_once __DIR__.'/publication_test_bootstrap.php';
require_once __DIR__.'/../src/PublicationPublisher.php';
require_once __DIR__.'/../src/FalabellaFeedService.php';
$checks=0;
function sequentialCheck(bool $ok,string $label):void {global $checks;if (!$ok) throw new RuntimeException($label);$checks++;}
$accounts=array_map(fn($s)=>['name'=>$s,'user_id'=>$s.'@example.invalid','api_key'=>'fake-key-'.$s],PublicationPreview::STORES);
$client=new class {
    public function getCategoryTree(array $a):array {return ['SuccessResponse'=>['Body'=>['Categories'=>['Category'=>['CategoryId'=>'1','Name'=>'Test','Children'=>[]]]]]];}
    public function getCategoryAttributes(array $a,string $id):array {return ['SuccessResponse'=>['Body'=>['Attribute'=>['Name'=>'Name','FeedName'=>'Name','Options'=>[]]]]];}
    public function getPublicationProducts(array $a,array $skus,int $offset=0):array {return ['SuccessResponse'=>['Body'=>['Products'=>['Product'=>[]]]]];}
    public function getPublicationDeletedProducts(array $a,int $offset=0):array {return ['SuccessResponse'=>['Body'=>['Products'=>['Product'=>[]]]]];}
};
// Real submitFeed + real signer on the SAME service instance. Only socket I/O is replaced.
$feeds=new class('https://example.invalid/?','9.9') extends FalabellaFeedService {
    public array $calls=[];
    public string $mode='ok';
    protected function publicationRequest(string $url,?string $xml):array {
        parse_str(parse_url($url,PHP_URL_QUERY),$q);
        $this->calls[]=['query'=>$q,'xml'=>$xml];
        // Cross a timestamp second without any real network I/O: the next call
        // must regenerate its timestamp instead of reusing the first URL.
        if ($this->mode==='ok' && count($this->calls)===1) usleep(1100000);
        if ($q['UserID']==='OfertasImperdibles@example.invalid') {
            if ($this->mode==='unexpected_exception') throw new RuntimeException('fake-key-Abizi Signature=private https://secret.invalid');
            if ($this->mode==='transport_error') return ['http_code'=>0,'transport_error'=>true,'data'=>null];
            if ($this->mode==='http_error') return ['http_code'=>429,'data'=>null];
            if ($this->mode==='falabella_error_response') return ['http_code'=>200,'data'=>['ErrorResponse'=>['Head'=>['ErrorMessage'=>'Límite fake-key-CrazyFamily OfertasImperdibles@example.invalid https://example.invalid/?Signature=private']]]];
            if ($this->mode==='invalid_success_response') return ['http_code'=>200,'data'=>null];
            if ($this->mode==='wrong_action') return ['http_code'=>200,'data'=>['SuccessResponse'=>['Head'=>['RequestAction'=>'Image','RequestId'=>'22222222-1234-1234-1234-123456789abc']]]];
            if ($this->mode==='missing_request_id') return ['http_code'=>200,'data'=>['SuccessResponse'=>['Head'=>['RequestAction'=>'ProductCreate']]]];
        }
        $prefix=['CrazyFamily@example.invalid'=>'11111111','OfertasImperdibles@example.invalid'=>'22222222','Abizi@example.invalid'=>'33333333'][$q['UserID']];
        return ['http_code'=>200,'data'=>['SuccessResponse'=>['Head'=>['RequestId'=>$prefix.'-1234-1234-1234-123456789abc','RequestAction'=>'ProductCreate']]]];
    }
};
$operators=['CrazyFamily'=>'testcf','OfertasImperdibles'=>'testoi','Abizi'=>'testab'];
$publisher=new PublicationPublisher($client,$feeds,$accounts,['status'=>'active','operators'=>$operators]);
$tmp=tempnam(sys_get_temp_dir(),'sequence-');
file_put_contents($tmp,"SellerSku,PrimaryCategory,Name,Description,Brand,Price,Stock,ConditionType,PackageLength,PackageWidth,PackageHeight,PackageWeight\nTEST,1,Test,Description,Brand,10,0,Nuevo,2.5,23,33,2.5\n");
try {
    foreach (['ok','transport_error','http_error','falabella_error_response','invalid_success_response','missing_request_id','unexpected_exception','wrong_action'] as $mode) {
        $feeds->mode=$mode;$feeds->calls=[];$before=time();
        // Transport isolation regression only: explicit independent calls, not an
        // automatic queue. Queue stop/advance policy is tested in queue_test.cjs.
        $r=['stores'=>[]];
        foreach (PublicationPreview::STORES as $store) {
            try {
                $receipt=$publisher->publish($tmp,'test.csv',['store'=>$store,'confirm'=>'PUBLICAR']);
                $r['stores'][$store]=array_replace($receipt,['status'=>'submitted']);
            } catch (PublicationSubmissionException $e) {
                $r['stores'][$store]=['status'=>'submission_unknown']+$e->diagnostic();
            }
        }
        sequentialCheck(count($feeds->calls)===3,'Tres intentos sin retry: '.$mode);
        sequentialCheck(array_column(array_column($feeds->calls,'query'),'UserID')===array_column($accounts,'user_id'),'Orden y cuentas propias');
        foreach ($feeds->calls as $i=>$call) {
            $q=$call['query'];$signature=$q['Signature'];unset($q['Signature']);ksort($q);
            sequentialCheck(hash_equals(hash_hmac('sha256',http_build_query($q,'','&',PHP_QUERY_RFC3986),$accounts[$i]['api_key']),$signature),'Firma propia calculada correctamente');
            sequentialCheck(strtotime($q['Timestamp'])>=$before && strtotime($q['Timestamp'])<=time(),'Timestamp generado en esta operación');
            sequentialCheck($q['Action']==='ProductCreate' && $q['Version']==='1.0' && $q['Format']==='JSON','Action y versión independientes del default');
            sequentialCheck(str_contains($call['xml'],'<OperatorCode>'.$operators[$accounts[$i]['name']].'</OperatorCode>') && !str_contains($call['xml'],'<Image>'),'XML de la tienda correcta sin Image');
        }
        sequentialCheck(count(array_unique(array_column(array_column($feeds->calls,'query'),'Signature')))===3,'Tres firmas distintas');
        sequentialCheck($r['stores']['CrazyFamily']['status']==='submitted' && $r['stores']['Abizi']['status']==='submitted','Primera y tercera conservadas');
        if ($mode==='ok') {
            sequentialCheck(count(array_unique(array_column($r['stores'],'request_id')))===3,'Tres RequestId distintos');
            sequentialCheck(strtotime($feeds->calls[1]['query']['Timestamp'])>strtotime($feeds->calls[0]['query']['Timestamp']),'Timestamp regenerado por solicitud, no reutilizado');
        }
        else {
            $s=$r['stores']['OfertasImperdibles'];
            sequentialCheck($s['status']==='submission_unknown' && $s['diagnostic_code']===($mode==='wrong_action'?'invalid_success_response':$mode),'Diagnóstico específico sin afirmar ausencia');
            if ($mode==='http_error') sequentialCheck($s['http_status']===429,'HTTP status conservado');
            if ($mode==='falabella_error_response') sequentialCheck(str_contains($s['message'],'Límite'),'Mensaje sanitizado útil');
        }
        $encoded=json_encode($r);
        sequentialCheck(!str_contains($encoded,'fake-key-') && !str_contains($encoded,'@example') && !str_contains($encoded,'Signature') && !str_contains($encoded,'https:'),'Respuesta sin secretos');
    }
    echo "$checks comprobaciones secuenciales con servicio real y transporte simulado correctas. Cero sockets.\n";
} finally {unlink($tmp);}
