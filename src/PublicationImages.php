<?php
declare(strict_types=1);
require_once __DIR__.'/ImageBuilder.php';
require_once __DIR__.'/PublicationPreview.php';

/** Bounded read-only image verification. Never infers completeness from SKU existence. */
final class PublicationImages
{
    private array $cache=[];
    public function __construct(private object $client) {}

    public function inspect(array $account,array $expected):array
    {
        $key=hash('sha256',json_encode([$account['name'],$account['user_id'],$expected]));
        if (isset($this->cache[$key])) return $this->cache[$key];
        $checks=array_fill_keys(array_keys($expected),['status'=>'no_comprobado']);
        foreach (array_chunk(array_keys($expected),20) as $batch) {
            $batch=array_map('strval',$batch);
            try {
                $found=[];$complete=false;
                for ($offset=0;$offset<1000;$offset+=100) {
                    $response=$this->client->getPublicationProducts($account,$batch,$offset);
                    if (isset($response['ErrorResponse']) || !array_key_exists('Products',$response['SuccessResponse']['Body']??[])) throw new RuntimeException();
                    $products=PublicationPreview::nodes($response['SuccessResponse']['Body']['Products'],'Product','SellerSku');
                    if (count($products)>100) throw new RuntimeException();
                    foreach ($products as $product) {
                        $sku=$product['SellerSku']??null;
                        if (!is_string($sku) || !in_array($sku,$batch,true) || isset($found[$sku])) throw new RuntimeException();
                        $found[$sku]=$product;
                    }
                    if (count($products)<100) {$complete=true;break;}
                }
                if (!$complete) throw new RuntimeException();
                foreach ($batch as $sku) {
                    if (!isset($found[$sku])) continue;
                    $checks[$sku]=self::compare($found[$sku],$expected[$sku]);
                }
            } catch (Throwable $e) { /* No raw API responses or signed URLs. */ }
        }
        return $this->cache[$key]=$checks;
    }

    public static function compare(array $product,array $expected):array
    {
        $units=PublicationPreview::nodes($product['BusinessUnits']??[], 'BusinessUnit','OperatorCode');
        foreach ($units as $unit) if (($unit['Status']??'')==='deleted') return ['status'=>'no_comprobado'];
        if (($product['Status']??'')==='deleted') return ['status'=>'no_comprobado'];
        if (!array_key_exists('Images',$product) || !array_key_exists('MainImage',$product)) return ['status'=>'unverified','reason'=>'La API no informa ambas colecciones de imágenes.'];
        $main=$product['MainImage']; $raw=$product['Images'];
        if (!is_string($main)) return ['status'=>'unverified'];
        if ($raw==='' || $raw===[]) $urls=[];
        elseif (is_array($raw) && array_key_exists('Image',$raw)) {
            $urls=is_string($raw['Image'])?[$raw['Image']]:$raw['Image'];
            if (!is_array($urls) || !array_is_list($urls)) return ['status'=>'unverified'];
        } else return ['status'=>'unverified'];
        foreach ($urls as $url) if (!is_string($url) || !filter_var($url,FILTER_VALIDATE_URL)) return ['status'=>'unverified'];
        if ($main==='' && !$urls) return ['status'=>'missing','current_count'=>0,'expected_count'=>count($expected)];
        if ($main==='' || !$urls || !in_array($main,$urls,true)) return ['status'=>'unverified','current_count'=>count($urls)];
        if ($urls===$expected && $main===($expected[0]??null)) return ['status'=>'complete','current_count'=>count($urls),'expected_count'=>count($expected)];
        // CDN URLs can differ from original URLs. Counts alone never prove equivalence.
        return ['status'=>count($urls)<count($expected)?'incomplete':'unverified','current_count'=>count($urls),'expected_count'=>count($expected),'reason'=>'No se puede confirmar equivalencia u orden con las URLs del Excel; requiere revisión y autorización de reemplazo.'];
    }

    public function readiness(array $prepared,array $preview,array $accounts,bool $replace=false):array
    {
        $result=[];
        try {$images=(new ImageBuilder())->build($prepared['products']);}
        catch (InvalidArgumentException $e) {
            foreach (PublicationPreview::STORES as $store) $result[$store]=['status'=>'blocked','reasons'=>[$e->getMessage()],'phases'=>['ProductCreate'=>'blocked','Image'=>'blocked']];
            return $result;
        }
        foreach (PublicationPreview::STORES as $store) {
            $base=$prepared['store_readiness'][$store];
            $result[$store]=['status'=>'blocked','reasons'=>$base['reasons'],'phases'=>['ProductCreate'=>'blocked','Image'=>'blocked']];
            if ($base['status']==='ready') {
                $result[$store]=['status'=>'ready','reasons'=>[],'phases'=>['ProductCreate'=>'pending','Image'=>'pending'],'images_count'=>$images['images_count']];
                continue;
            }
            $matches=array_values(array_filter($accounts,fn($a)=>($a['name']??'')===$store));
            if (count($matches)!==1 || empty($matches[0]['user_id']) || empty($matches[0]['api_key'])) continue;
            $existing=true;
            foreach ($preview['rows'] as $row) if (($row['store_checks'][$store]['status']??'')!=='existente') $existing=false;
            if (!$existing) continue; // Mixed existing/new, deleted or unknown: no partial ProductCreate.
            $checks=$this->inspect($matches[0],$images['images_by_sku']);
            $eligible=[];$reasons=[];
            foreach ($checks as $sku=>$check) {
                $state=$check['status'];
                if ($state==='complete') continue;
                if ($state==='missing' || ($replace && in_array($state,['incomplete','unverified'],true))) $eligible[]=(string)$sku;
                else $reasons[]=$state==='no_comprobado'?'No se pudo verificar el producto actual.':'Imágenes no equivalentes o no verificables; autoriza explícitamente el reemplazo tras revisarlas.';
            }
            $result[$store]=['status'=>$reasons?'blocked':($eligible?'ready':'complete'),'reasons'=>array_values(array_unique($reasons)),
                'phases'=>['ProductCreate'=>'skipped','Image'=>$reasons?'blocked':($eligible?'pending':'skipped')],
                'image_checks'=>$checks,'image_skus'=>$eligible,'images_count'=>array_sum(array_map(fn($s)=>count($images['images_by_sku'][$s]),$eligible)),
                'message'=>$eligible?'Producto existente; solo Image.':'Imágenes equivalentes ya presentes; no enviar.'];
        }
        return $result;
    }
}
