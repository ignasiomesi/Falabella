<?php
declare(strict_types=1);
require_once __DIR__.'/publication_test_bootstrap.php';
require_once __DIR__.'/../src/ProductCreateBuilder.php';
$checks=0;
function deletedCheck(bool $ok,string $message): void {
    global $checks;
    if (!$ok) throw new RuntimeException($message);
    $checks++; echo 'OK: '.$message.PHP_EOL;
}
$client=new class {
    public array $history=[];
    public array $calls=[];
    public bool $failAll=false;
    public bool $failDeleted=false;
    public bool $repeat=false;
    public bool $missing=false;
    public function getPublicationProducts(array $a,array $skus,int $offset=0): array {
        if ($this->failAll) throw new RuntimeException('private transport detail');
        $products=in_array('RIP-913-XS',$skus,true)?[['SellerSku'=>'RIP-913-XS']]:[];
        return ['SuccessResponse'=>['Body'=>['Products'=>['Product'=>$products]]]];
    }
    public function getPublicationDeletedProducts(array $a,int $offset=0): array {
        $this->calls[]=$a['name'].':'.$offset;
        if ($this->failDeleted) return ['ErrorResponse'=>[]];
        if ($this->missing) return ['SuccessResponse'=>['Body'=>[]]];
        return ['SuccessResponse'=>['Body'=>['Products'=>['Product'=>array_map(fn($s)=>['SellerSku'=>$s],array_slice($this->history,$this->repeat?0:$offset,100))]]]];
    }
};
$accounts=array_combine(PublicationPreview::STORES,array_map(fn($s)=>['name'=>$s],PublicationPreview::STORES));
$method=new ReflectionMethod(PublicationPreview::class,'storeChecks');
$run=fn($skus)=>$method->invoke(new PublicationPreview($client,array_values($accounts)),$accounts,$skus);
$target='RIP-2217-XS';
$client->history=[$target.'_DELETED_2026-09-22_17-56-59'];
$result=$run(['RIP-913-XS',$target,'NEW']);
foreach (PublicationPreview::STORES as $store) {
    deletedCheck($result[$store]['RIP-913-XS']==='existente',$store.': actual existente');
    deletedCheck($result[$store][$target]==='eliminado',$store.': historial eliminado');
    deletedCheck($result[$store]['NEW']==='disponible',$store.': disponible tras ambas consultas');
}
deletedCheck(count($client->calls)===3,'Una consulta de historial por tienda para varios SKU');
$client->calls=[]; $run(['RIP-913-XS']);
deletedCheck(!$client->calls,'No consulta deleted si todos existen');
$client->failDeleted=true;
$result=$run(['RIP-913-XS',$target]);
deletedCheck($result['Abizi'][$target]==='no_comprobado' && $result['Abizi']['RIP-913-XS']==='existente','Fallo deleted conserva desconocido y existente');
$client->failDeleted=false; $client->failAll=true; $client->calls=[];
deletedCheck($run([$target])['Abizi'][$target]==='no_comprobado' && !$client->calls,'Fallo all nunca significa disponible');
$client->failAll=false;
foreach ([$target.'_DELETED_manual',$target.'2_DELETED_2026-09-22_17-56-59',$target.'_DELETED_2026-09-22_17-56-59_extra',
    $target.'_DELETED_2026-02-30_17-56-59',$target.'_DELETED_2026-09-22_25-56-59',$target.'_DELETED_manual_DELETED_2026-09-22_17-56-59'] as $bad) {
    $client->history=[$bad];
    deletedCheck($run([$target])['Abizi'][$target]==='disponible','No confunde patrón: '.$bad);
}
$client->history=array_map(fn($i)=>'OTHER-'.$i,range(1,100));
$client->history[]=$target.'_DELETED_2026-09-22_17-56-59'; $client->calls=[];
deletedCheck($run([$target])['Abizi'][$target]==='eliminado' && count($client->calls)===6,'Encuentra historial en segunda página');
$client->repeat=true;
deletedCheck($run([$target])['Abizi'][$target]==='no_comprobado','Página repetida no demuestra ausencia');
$client->repeat=false; $client->history=array_map(fn($i)=>'OTHER-'.$i,range(1,1000));$client->calls=[];
deletedCheck($run([$target])['Abizi'][$target]==='no_comprobado' && count($client->calls)===30,'Tope de diez páginas deja consulta incompleta');
$client->missing=true;
deletedCheck($run([$target])['Abizi'][$target]==='no_comprobado','Respuesta sin Products no verificable');
$client->missing=false; $client->history=[];$client->calls=[];
$run(array_map(fn($i)=>'NEW-'.$i,range(1,41)));
deletedCheck(count($client->calls)===3,'Tres batches all reutilizan una exploración deleted por tienda');
$preview=['success'=>true,'invalid_rows'=>0,'detected_categories'=>['1'],
    'category_metadata'=>['1'=>['attributes'=>[['Name'=>'Name','FeedName'=>'Name']]]],
    'rows'=>[['valid'=>true,'errors'=>[],'warnings'=>[],'row_number'=>5,'seller_sku'=>$target,'category'=>'1',
        'store_checks'=>array_fill_keys(PublicationPreview::STORES,['status'=>'eliminado']),
        'normalized_data'=>['base'=>['SellerSku'=>$target,'Name'=>'Producto','Description'=>'Descripción','Brand'=>'Marca','PrimaryCategory'=>'1','Price'=>'10','Stock'=>'0'],'attributes'=>[]]]]];
$builder=new ProductCreateBuilder(['status'=>'active','operators'=>array_fill_keys(PublicationPreview::STORES,'facl')]);
$built=$builder->build($preview,PublicationPreview::STORES);
foreach ($built['store_readiness'] as $store=>$ready) deletedCheck($ready['creation_blocked'] && $ready['status']==='blocked' && $ready['deleted_sku_count']===1 && $ready['unchecked_sku_count']===0 && str_contains(implode(' ',$ready['reasons']),'reutilización del SKU no está confirmada'),$store.': builder bloquea eliminado con motivo explícito');
echo $checks.' comprobaciones de historial eliminado correctas. Sin HTTP ni BD.'.PHP_EOL;
