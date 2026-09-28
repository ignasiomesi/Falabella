<?php
declare(strict_types=1);
require_once __DIR__.'/publication_test_bootstrap.php';
require_once __DIR__.'/../src/PublicationPublisher.php';
require_once __DIR__.'/../src/FalabellaFeedService.php';
$checks=0;
function imageCheck(bool $ok,string $label):void {global $checks;if (!$ok) throw new RuntimeException($label);$checks++;}
function imageReject(callable $fn,string $label):void {try {$fn();} catch (InvalidArgumentException|RuntimeException $e) {imageCheck(true,$label);return;}throw new LogicException($label);}
$builder=new ImageBuilder();
$urls=['MainImage'=>'https://example.invalid/main.jpg?a=1&b=2','Image2'=>'https://example.invalid/2.png','Image3'=>'https://example.invalid/3.jpg'];
$built=$builder->build([['SellerSku'=>'SKU&<1>','images'=>array_reverse($urls,true)]]);
$doc=new DOMDocument();imageCheck($doc->loadXML($built['xml'],LIBXML_NONET),'DOM XML válido');
$xp=new DOMXPath($doc);
imageCheck($xp->evaluate('string(/Request/ProductImage/SellerSku)')==='SKU&<1>','SellerSku escapado');
imageCheck($xp->evaluate('string(/Request/ProductImage/Images/Image[1])')===$urls['MainImage'],'Primera URL principal aunque input desordenado');
imageCheck($xp->evaluate('string(/Request/ProductImage/Images/Image[3])')===$urls['Image3'],'Orden de adicionales');
imageCheck($built['images_count']===3 && $xp->query('/Request/Product')->length===0,'XML Image separado de ProductCreate');
$eight=array_combine(ImageBuilder::FIELDS,array_map(fn($i)=>'https://example.invalid/'.$i.'.jpg',range(1,8)));
imageCheck($builder->build([['SellerSku'=>'8','images'=>$eight]])['images_count']===8,'Ocho imágenes soportadas');
foreach ([[],['Image2'=>$urls['Image2']],$eight+['Image9'=>'https://example.invalid/9.jpg'],['MainImage'=>'file:///etc/passwd'],['MainImage'=>'https://user:secret@example.invalid/a.jpg'],['MainImage'=>'javascript:alert(1)']] as $bad) imageReject(fn()=>$builder->build([['SellerSku'=>'X','images'=>$bad]]),'Imágenes inválidas rechazadas');
imageReject(fn()=>$builder->build([['SellerSku'=>'X','images'=>$urls],['SellerSku'=>'X','images'=>$urls]]),'SKU duplicado rechazado');
$accounts=array_map(fn($s)=>['name'=>$s,'user_id'=>$s.'@example.invalid','api_key'=>'fake-secret-'.$s],PublicationPreview::STORES);
$client=new class($urls) {
    public string $mode='missing';
    public function __construct(public array $urls) {}
    public function getCategoryTree(array $a):array {return ['SuccessResponse'=>['Body'=>['Categories'=>['Category'=>['CategoryId'=>'2898','Name'=>'Test','Children'=>[]]]]]];}
    public function getCategoryAttributes(array $a,string $id):array {return ['SuccessResponse'=>['Body'=>['Attribute'=>['Name'=>'Name','FeedName'=>'Name','Options'=>[]]]]];}
    public function getPublicationProducts(array $a,array $skus,int $offset=0):array {
        if ($this->mode==='transport') throw new RuntimeException('secret');
        $products=[];
        foreach ($skus as $sku) {
            if ($this->mode==='new') continue;
            $p=['SellerSku'=>$sku,'BusinessUnits'=>['BusinessUnit'=>['OperatorCode'=>'facl','Status'=>'active']]];
            if ($this->mode==='missing') $p+=['MainImage'=>'','Images'=>''];
            if ($this->mode==='complete') $p+=['MainImage'=>$this->urls['MainImage'],'Images'=>['Image'=>array_values($this->urls)]];
            if ($this->mode==='incomplete') $p+=['MainImage'=>$this->urls['MainImage'],'Images'=>['Image'=>$this->urls['MainImage']]];
            if ($this->mode==='different') $p+=['MainImage'=>'https://cdn.invalid/other.jpg','Images'=>['Image'=>['https://cdn.invalid/other.jpg','https://cdn.invalid/2.jpg','https://cdn.invalid/3.jpg']]];
            if ($this->mode==='deleted') $p['BusinessUnits']['BusinessUnit']['Status']='deleted';
            $products[]=$p;
        }
        return ['SuccessResponse'=>['Body'=>['Products'=>['Product'=>$products]]]];
    }
    public function getPublicationDeletedProducts(array $a,int $offset=0):array {return ['SuccessResponse'=>['Body'=>['Products'=>['Product'=>[]]]]];}
};
$feeds=new class('https://example.invalid/?','9.9') extends FalabellaFeedService {
    public array $posts=[];
    public string $status='Finished'; public int $failed=0; public array $errors=[];
    public string $feedAction='ProductCreate'; public string $responseAction='Image'; public string $id='22222222-1234-1234-1234-123456789abc';
    protected function publicationRequest(string $url,?string $xml):array {
        parse_str(parse_url($url,PHP_URL_QUERY),$q);
        if ($xml!==null) {
            $this->posts[]=['query'=>$q,'xml'=>$xml];
            return ['http_code'=>200,'data'=>['SuccessResponse'=>['Head'=>['RequestId'=>$this->id,'RequestAction'=>$this->responseAction]]]];
        }
        return ['http_code'=>200,'data'=>['SuccessResponse'=>['Body'=>['FeedDetail'=>['Feed'=>$q['FeedID'],'Action'=>$this->feedAction,'Status'=>$this->status,'TotalRecords'=>'7','ProcessedRecords'=>'7','FailedRecords'=>(string)$this->failed,'FeedErrors'=>$this->errors]]]]];
    }
};
$config=['status'=>'active','operators'=>array_fill_keys(PublicationPreview::STORES,'facl')];
$publisher=new PublicationPublisher($client,$feeds,$accounts,$config);
$path=tempnam(sys_get_temp_dir(),'image-test-');$h=fopen($path,'w');
fputcsv($h,['SellerSku','PrimaryCategory','Name','Description','Brand','Price','Stock','ConditionType','PackageLength','PackageWidth','PackageHeight','PackageWeight','MainImage','Image2','Image3']);
foreach (['XS','S','M','L','XL','XXL','XXS'] as $size) fputcsv($h,array_merge(['RIP-2514-'.$size,'2898','Test','Description','Brand','10','0','Nuevo','2.5','23','33','2.5'],array_values($urls)));
fclose($h);
$input=['store'=>'CrazyFamily','confirm'=>'PUBLICAR_IMAGENES'];
try {
    $plan=$publisher->prepareQueue($path,'2514.csv',['confirm'=>'PUBLICAR_TODAS']);
    imageCheck($plan['queue']===PublicationPreview::STORES && !$feeds->posts,'2514: tres elegibles; cero POST al preparar');
    foreach (PublicationPreview::STORES as $s) {
        imageCheck($plan['stores'][$s]['phases']===['ProductCreate'=>'skipped','Image'=>'pending'],'Recuperación solo Image');
        imageCheck($plan['stores'][$s]['images_count']===21,'21 imágenes por tienda');
    }
    $r=$publisher->publishImages($path,'2514.csv',$input);
    imageCheck($r['request_action']==='Image' && $r['images_count']===21 && $r['products_count']===7,'Receipt Image separado');
    $call=$feeds->posts[0];
    imageCheck($call['query']['Action']==='Image' && $call['query']['Version']==='1.0' && $call['query']['UserID']===$accounts[0]['user_id'],'Image 1.0 cuenta correcta');
    $doc->loadXML($call['xml']);imageCheck((new DOMXPath($doc))->query('/Request/ProductImage')->length===7,'Siete ProductImage');
    imageCheck(!str_contains(json_encode($r),'fake-secret') && !str_contains(json_encode($r),'Signature'),'Respuesta sin secretos');
    $feeds->posts=[];
    $client->mode='complete';
    $plan=$publisher->prepareQueue($path,'2514.csv',['confirm'=>'PUBLICAR_TODAS']);
    imageCheck(!$plan['queue'] && $plan['stores']['CrazyFamily']['status']==='complete','Completas: sin ProductCreate ni Image');
    imageCheck($publisher->publishImages($path,'2514.csv',$input)['status']==='skipped' && !$feeds->posts,'Revalidación evita reemplazar equivalentes');
    foreach (['incomplete','different','unverified'] as $mode) {
        $client->mode=$mode;
        imageReject(fn()=>$publisher->publishImages($path,'2514.csv',$input),'No reemplaza '.$mode.' sin autorización');
        imageCheck(!$feeds->posts,'Cero envíos sin consentimiento');
        $p=$publisher->prepareQueue($path,'2514.csv',['confirm'=>'PUBLICAR_TODAS','replace_images'=>'REEMPLAZAR_IMAGENES']);
        imageCheck(count($p['queue'])===3,'Reemplazo requiere token explícito');
        $publisher->publishImages($path,'2514.csv',$input+['replace_images'=>'REEMPLAZAR_IMAGENES']);
        imageCheck(count($feeds->posts)===1,'Un Image autorizado');$feeds->posts=[];
    }
    foreach (['new','transport','deleted'] as $mode) {
        $client->mode=$mode;imageReject(fn()=>$publisher->publishImages($path,'2514.csv',$input+['replace_images'=>'REEMPLAZAR_IMAGENES']),'Reemplazo no omite '.$mode);imageCheck(!$feeds->posts,'Sin Image');
    }
    $client->mode='new';$plan=$publisher->prepareQueue($path,'2514.csv',['confirm'=>'PUBLICAR_TODAS']);
    imageCheck($plan['stores']['CrazyFamily']['phases']===['ProductCreate'=>'pending','Image'=>'pending'],'Nuevos: ambas fases');
    $client->mode='missing';
    foreach (['Queued','Processing','Error','Canceled'] as $status) {
        $feeds->status=$status;
        imageReject(fn()=>$publisher->publishImages($path,'2514.csv',$input+['product_feed_id'=>'11111111-1234-1234-1234-123456789abc']),'ProductCreate '.$status.' bloquea Image');
        imageCheck(!$feeds->posts,'Cero Image antes de éxito');
    }
    $feeds->status='Finished';$feeds->failed=1;
    imageReject(fn()=>$publisher->publishImages($path,'2514.csv',$input+['product_feed_id'=>'11111111-1234-1234-1234-123456789abc']),'Finished con fallos bloquea');
    $feeds->failed=0;$feeds->errors=['Error'=>['Message'=>'error']];
    imageReject(fn()=>$publisher->publishImages($path,'2514.csv',$input+['product_feed_id'=>'11111111-1234-1234-1234-123456789abc']),'FeedErrors bloquean');$feeds->errors=[];
    $publisher->publishImages($path,'2514.csv',$input+['product_feed_id'=>'11111111-1234-1234-1234-123456789abc']);
    imageCheck(count($feeds->posts)===1,'Image solo tras Finished sin errores');$feeds->posts=[];
    $feeds->feedAction='Image';
    $r=$publisher->feedStatus(['store'=>'CrazyFamily','feed_id'=>$feeds->id,'phase'=>'Image']);
    imageCheck($r['action']==='Image' && $r['finished_without_errors'],'FeedStatus Image reconocido');
    imageReject(fn()=>$publisher->feedStatus(['store'=>'CrazyFamily','feed_id'=>$feeds->id]),'No mezcla fases FeedStatus');
    $feeds->responseAction='ProductCreate';
    imageReject(fn()=>$publisher->publishImages($path,'2514.csv',$input),'RequestAction incorrecto rechazado');$feeds->posts=[];
    foreach (['xml','Action','OperatorCode','api_key','Signature','ready','images'] as $key) imageReject(fn()=>$publisher->publishImages($path,'2514.csv',$input+[$key=>'bad']),'Entrada arbitraria rechazada');
    imageReject(fn()=>$publisher->publishImages($path,'2514.csv',$input+['replace_images'=>'true']),'Reemplazo ambiguo rechazado');
    echo "$checks comprobaciones Image correctas. Transporte íntegramente simulado.\n";
} finally {unlink($path);}
