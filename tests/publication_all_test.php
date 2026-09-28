<?php
declare(strict_types=1);
require_once __DIR__.'/publication_test_bootstrap.php';
require_once __DIR__.'/../src/PublicationPublisher.php';
$checks=0;
function verifyAll(bool $ok,string $message):void {global $checks;if (!$ok) throw new RuntimeException($message);$checks++;}
$client=new class {
    public array $modes=[];
    public function getCategoryTree(array $a):array {return ['SuccessResponse'=>['Body'=>['Categories'=>['Category'=>['CategoryId'=>'1','Name'=>'Test','Children'=>[]]]]]];}
    public function getCategoryAttributes(array $a,string $id):array {return ['SuccessResponse'=>['Body'=>['Attribute'=>['Name'=>'Name','FeedName'=>'Name','Options'=>[]]]]];}
    public function getPublicationProducts(array $a,array $skus,int $offset=0):array {
        $mode=$this->modes[$a['name']]??'disponible';
        if ($mode==='no_comprobado') throw new RuntimeException('private');
        return ['SuccessResponse'=>['Body'=>['Products'=>['Product'=>$mode==='existente'?array_map(fn($s)=>['SellerSku'=>$s],$skus):[]]]]];
    }
    public function getPublicationDeletedProducts(array $a,int $offset=0):array {
        return ['SuccessResponse'=>['Body'=>['Products'=>['Product'=>($this->modes[$a['name']]??'')==='eliminado'?[['SellerSku'=>'NEW_DELETED_2026-09-22_12-00-00']]:[]]]]];
    }
};
$feeds=new class {
    public array $calls=[];
    public array $modes=[];
    public function submitFeed(array $a,string $action,string $xml,string $version):array {
        $this->calls[]=[$a['name'],$action,$version,$xml];
        $mode=$this->modes[$a['name']]??'';
        if ($mode==='throw') throw new RuntimeException('secret api_key');
        return ['http_code'=>200,'data'=>['SuccessResponse'=>['Head'=>['RequestAction'=>'ProductCreate','RequestId'=>$mode==='missing'?null:self::id($a['name'])]]]];
    }
    public static function id(string $store):string {return ['CrazyFamily'=>'11111111','OfertasImperdibles'=>'22222222','Abizi'=>'33333333'][$store].'-1234-1234-1234-123456789abc';}
    public function getPublicationFeedStatus(array $a,string $id):array {
        verifyAll($id===self::id($a['name']),'FeedID asociado a cuenta');
        return ['http_code'=>200,'data'=>['SuccessResponse'=>['Body'=>['FeedDetail'=>['Feed'=>$id,'Action'=>'ProductCreate','Status'=>'Finished','TotalRecords'=>'1','ProcessedRecords'=>'1','FailedRecords'=>$a['name']==='Abizi'?'1':'0','FeedErrors'=>[]]]]]];
    }
};
$accounts=array_map(fn($s)=>['name'=>$s,'user_id'=>'fake','api_key'=>'secret'],PublicationPreview::STORES);
$config=['status'=>'active','operators'=>array_fill_keys(PublicationPreview::STORES,'facl')];
$publisher=new PublicationPublisher($client,$feeds,$accounts,$config);
$tmp=tempnam(sys_get_temp_dir(),'publication-all-');
$csv="SellerSku,PrimaryCategory,Name,Description,Brand,Price,Stock,ConditionType,PackageLength,PackageWidth,PackageHeight,PackageWeight,MainImage\nNEW,1,Test,Description,Brand,10,0,Nuevo,2.5,23,33,2.5,https://example.invalid/main.jpg\n";
file_put_contents($tmp,$csv);
try {
    $lirio="SellerSku,PrimaryCategory,Name,Description,Brand,Price,Stock,ConditionType,PackageLength,PackageWidth,PackageHeight,PackageWeight,MainImage,Image2,Image3\n";
    foreach (['XS','S','M','L','XL','XXL','XXS'] as $size) $lirio.="RIP-LIRIO-1-$size,1,Test,Description,Brand,10,0,Nuevo,2.5,23,33,2.5,https://example.invalid/main.jpg,https://example.invalid/2.jpg,https://example.invalid/3.jpg\n";
    file_put_contents($tmp,$lirio);
    $plan=$publisher->prepareQueue($tmp,'lirio.csv',['confirm'=>'PUBLICAR_TODAS']);
    verifyAll($plan['queue']===PublicationPreview::STORES && $plan['products_count']===7,'Siete productos nuevos: tres tiendas verificables sin consentimiento de reemplazo');
    foreach ($plan['stores'] as $state) {
        verifyAll($state['phases']===['ProductCreate'=>'pending','Image'=>'pending'],'Producto nuevo permite ProductCreate seguido de Image');
        verifyAll($state['images_count']===21,'21 imagenes por tienda');
    }
    verifyAll(!$feeds->calls,'Preparacion LIRIO no envia ningun feed');
    file_put_contents($tmp,$csv);
    foreach ([3,2,1,0] as $count) {
        $client->modes=[];$feeds->calls=[];
        foreach (array_slice(PublicationPreview::STORES,$count) as $store) $client->modes[$store]='existente';
        $r=$publisher->prepareQueue($tmp,'test.csv',['confirm'=>'PUBLICAR_TODAS']);
        verifyAll(!$feeds->calls && $r['attempted_stores']===0,"$count ready: preparar cola nunca envía");
        verifyAll($r['queue']===array_slice(PublicationPreview::STORES,0,$count),'Orden estable');
        verifyAll(count(array_filter($r['stores'],fn($s)=>$s['status']==='blocked'))===3-$count,'Bloqueadas conservadas');
        foreach ($r['queue'] as $store) verifyAll($r['stores'][$store]['status']==='pending','Ready queda pending hasta ejecución controlada');
    }
    foreach (['existente','eliminado','no_comprobado'] as $mode) {
        $client->modes=array_fill_keys(PublicationPreview::STORES,$mode);$feeds->calls=[];
        $r=$publisher->prepareQueue($tmp,'test.csv',['confirm'=>'PUBLICAR_TODAS']);
        verifyAll(!$feeds->calls && $r['stores']['CrazyFamily']['blocked_checks']===[$mode],$mode.' bloquea');
    }
    $client->modes=[];

    foreach (['stores','store','xml','Action','OperatorCode','readiness','api_key','normalized_data'] as $key) {
        try {$publisher->prepareQueue($tmp,'test.csv',['confirm'=>'PUBLICAR_TODAS',$key=>'bad']);throw new LogicException('Input bypass');} catch (InvalidArgumentException $e) {verifyAll(!$feeds->calls,'Entrada rechazada '.$key);}
    }
    foreach (['throw','missing'] as $mode) {
        $feeds->calls=[];$feeds->modes=['OfertasImperdibles'=>$mode];
        $r=$publisher->prepareQueue($tmp,'test.csv',['confirm'=>'PUBLICAR_TODAS']);
        verifyAll(!$feeds->calls,'Plan no ejecuta transporte ni ante fallo simulado');
        $first=$publisher->publish($tmp,'test.csv',['store'=>'CrazyFamily','confirm'=>'PUBLICAR']);
        verifyAll($first['request_id']===$feeds::id('CrazyFamily'),'Receipt individual conservado');
        try {$publisher->publish($tmp,'test.csv',['store'=>'OfertasImperdibles','confirm'=>'PUBLICAR']);throw new LogicException('Expected failure');}
        catch (PublicationSubmissionException $e) {
            verifyAll($e->diagnosticCode===($mode==='throw'?'unexpected_exception':'missing_request_id'),'Diagnóstico individual disponible para detener cola');
            verifyAll(!str_contains(json_encode($e->diagnostic()),'secret'),'Sin secretos');
        }
        verifyAll(array_column($feeds->calls,0)===['CrazyFamily','OfertasImperdibles'],'Ningún envío implícito de la tercera cuenta');
    }
    foreach (PublicationPreview::STORES as $store) {
        $r=$publisher->feedStatus(['store'=>$store,'feed_id'=>$feeds::id($store)]);
        verifyAll($r['finished_without_errors']===($store!=='Abizi'),'Resultado final independiente');
    }
    $feeds->calls=[];
    file_put_contents($tmp,str_replace('NEW,1,Test,','NEW,1,,',$csv));
    $r=$publisher->prepareQueue($tmp,'test.csv',['confirm'=>'PUBLICAR_TODAS']);
    verifyAll(!$feeds->calls && $r['attempted_stores']===0,'Contenido inválido revalidado');
    echo "$checks comprobaciones multitienda correctas. Sin HTTP real.\n";
} finally {unlink($tmp);}
