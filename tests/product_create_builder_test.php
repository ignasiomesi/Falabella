<?php
declare(strict_types=1);
require_once __DIR__.'/publication_test_bootstrap.php';
require_once __DIR__.'/../src/ProductCreateBuilder.php';
$checks=0;
function pcCheck(bool $value,string $message): void { global $checks; if (!$value) throw new RuntimeException($message); $checks++; echo 'OK: '.$message.PHP_EOL; }
function pcReject(callable $action,string $message): void { try { $action(); } catch (InvalidArgumentException $e) { pcCheck(true,$message); return; } pcCheck(false,$message); }
$config=['status'=>'active','operators'=>array_fill_keys(PublicationPreview::STORES,'facl')];
$builder=new ProductCreateBuilder($config);
$attributes=[
    ['Name'=>'arbitrary_variant','FeedName'=>'ArbitraryVariant','GroupName'=>'Variation','IsGlobalAttribute'=>'0','AttributeType'=>'option'],
    ['Name'=>'custom_material','FeedName'=>'CustomMaterial','GroupName'=>'Specifications','IsGlobalAttribute'=>'0','AttributeType'=>'value'],
    ['Name'=>'system_custom','FeedName'=>'SystemCustom','GroupName'=>'Main','IsGlobalAttribute'=>'1','AttributeType'=>'system'],
    ['Name'=>'sale_start_date_falabella','FeedName'=>'SaleStartDateFalabella','AttributeType'=>'system'],
    ['Name'=>'price_falabella','FeedName'=>'PriceFalabella','AttributeType'=>'system'],
];
$preview=['success'=>true,'invalid_rows'=>0,'detected_categories'=>['273'],'category_metadata'=>['273'=>['error'=>null,'attributes'=>$attributes]],'rows'=>[]];
foreach (['XS','S','M','L','XL'] as $size) {
    $preview['rows'][]=['row_number'=>count($preview['rows'])+5,'valid'=>true,'errors'=>[],'warnings'=>[],
        'seller_sku'=>'TEST-'.$size,'category'=>'273','store_checks'=>array_fill_keys(PublicationPreview::STORES,['status'=>'existente']),
        'normalized_data'=>['base'=>['SellerSku'=>'TEST-'.$size,'ParentSku'=>'913','Name'=>'A & B <C> "D"',
            'Description'=>'<p>Descripción & detalles</p>','Brand'=>'Brand','PrimaryCategory'=>'273','ProductId'=>'0012345',
            'Price'=>'30290','Stock'=>'0','SpecialPrice'=>'27290','SpecialFromDate'=>'2026-08-11 00:00:00','SpecialToDate'=>'2026-09-30 00:00:00',
            'ConditionType'=>'Nuevo','PackageWidth'=>'22','PackageLength'=>'33','PackageHeight'=>'4','PackageWeight'=>'0.461',
            'SellerWarranty'=>'6 meses','MainImage'=>'https://example.invalid/main.jpg','Image2'=>'https://example.invalid/2.jpg','Image3'=>'',
            'Status'=>'inactive','OperatorCode'=>'untrusted'],
            'attributes'=>['ArbitraryVariant'=>$size,'CustomMaterial'=>'A & B','SystemCustom'=>'root value',
                'SaleStartDateFalabella'=>'2026-08-11 00:00:00','PriceFalabella'=>'30290']]];
}
$result=$builder->build($preview,PublicationPreview::STORES);
$doc=new DOMDocument(); pcCheck($doc->loadXML($result['xml'],LIBXML_NONET),'XML válido con DOMDocument'); $xp=new DOMXPath($doc);
pcCheck($xp->query('/Request/Product')->length===5,'Cinco productos');
pcCheck($xp->query('/Request/Product/ParentSku[text()="TEST-XS"]')->length===5,'Primer SellerSku del grupo se usa en todas las variantes');
pcCheck($result['products'][0]['ParentSku_original']==='913','Padre lógico original conservado');
pcCheck($xp->query('/Request/Product/ArbitraryVariant')->length===5 && $xp->query('//ProductData/ArbitraryVariant')->length===0,'Variación arbitraria ubicada por metadata');
pcCheck($xp->query('/Request/Product/ProductData/CustomMaterial')->length===5,'Atributo normal dinámico en ProductData');
pcCheck($xp->query('/Request/Product/SystemCustom')->length===5,'Atributo system directamente en Product');
pcCheck($xp->evaluate('string(/Request/Product[1]/Name)')===$preview['rows'][0]['normalized_data']['base']['Name'],'Caracteres especiales escapados sin cambiar el valor');
pcCheck($xp->evaluate('string(/Request/Product[1]/Description)')==='<p>Descripción & detalles</p>' && $xp->query('//Description/p')->length===0,'HTML de descripción es texto, no nodos XML');
pcCheck($xp->evaluate('string(/Request/Product[1]/ProductId)')==='0012345','Código de barras conserva ceros');
pcCheck($xp->query('//BusinessUnit/Status[text()="active"]')->length===5,'Status centralizado prevalece sobre Excel');
pcCheck($xp->query('//BusinessUnit/OperatorCode[text()="facl"]')->length===5,'Operador backend prevalece sobre Excel');
pcCheck($xp->query('//BusinessUnit/Stock[text()="0"]')->length===5,'Stock cero no se omite');
pcCheck($xp->query('//BusinessUnit/SpecialFromDate[text()="2026-08-11 00:00:00"]')->length===5,'Fecha normalizada en BusinessUnit');
pcCheck($xp->query('//PriceFalabella | //SaleStartDateFalabella')->length===0,'Sin nombres Seller Center duplicados en XML');
pcCheck($xp->query('//MainImage | //Image2 | //Images')->length===0 && count($result['products'][0]['images'])===2,'Imágenes separadas del XML y vacías omitidas');
pcCheck($xp->query('//*[not(*) and not(text())]')->length===0,'Sin elementos hoja vacíos');
foreach ($result['store_readiness'] as $store=>$ready) pcCheck($ready['creation_blocked'] && $ready['existing_sku_count']===5 && $ready['xml_prepared'],'Existentes bloquean '.$store.' sin impedir diagnóstico');
$available=$preview;
foreach ($available['rows'] as &$row) $row['store_checks']=array_fill_keys(PublicationPreview::STORES,['status'=>'disponible']); unset($row);
pcCheck($builder->build($available,PublicationPreview::STORES)['store_readiness']['Abizi']['status']==='ready','Tienda disponible ready');
$available['rows'][0]['store_checks']['Abizi']['status']='no_comprobado';
pcCheck($builder->build($available,PublicationPreview::STORES)['store_readiness']['Abizi']['status']==='blocked','Consulta incierta bloquea creación');
$missingConfig=$config; unset($missingConfig['operators']['Abizi']);
$missing=(new ProductCreateBuilder($missingConfig))->build($preview,PublicationPreview::STORES);
pcCheck(!$missing['store_readiness']['Abizi']['xml_prepared'] && !isset($missing['xml_by_store']['Abizi']),'Configuración faltante no inventa operador ni XML');
pcCheck($builder->build($preview,['CrazyFamily'])['store_readiness']['Abizi']['creation_blocked'],'Cuenta no configurada bloqueada');
$different=$config; $different['operators']['Abizi']='fape';
$differentResult=(new ProductCreateBuilder($different))->build($preview,PublicationPreview::STORES);
pcCheck($differentResult['xml']===null && str_contains($differentResult['xml_by_store']['Abizi'],'<OperatorCode>fape</OperatorCode>'),'XML separado cuando operadores difieren');
$single=$preview; $single['rows']=[$preview['rows'][0]]; $single['rows'][0]['normalized_data']['base']['ParentSku']='';
$one=$builder->build($single,PublicationPreview::STORES);
pcCheck(!str_contains($one['xml'],'<ParentSku>'),'Producto independiente no recibe ParentSku');
$single['rows'][0]['normalized_data']['base']['ParentSku']='TEST-XS';
pcCheck(!str_contains($builder->build($single,PublicationPreview::STORES)['xml'],'<ParentSku>'),'Autorreferencia sin variantes se omite');
$single['rows'][0]['normalized_data']['base']['ParentSku']='913';
pcReject(fn()=>$builder->build($single,PublicationPreview::STORES),'Grupo incompleto no se transforma arbitrariamente');
$bad=$preview; $bad['rows'][0]['valid']=false;
pcReject(fn()=>$builder->build($bad,PublicationPreview::STORES),'Filas inválidas no producen XML parcial');
$bad=$preview; $bad['rows'][0]['normalized_data']['base']['Name']="Invalid\x01";
pcReject(fn()=>$builder->build($bad,PublicationPreview::STORES),'Caracteres XML 1.0 prohibidos rechazados');
$bad=$preview; $bad['rows'][0]['warnings'][]='Columna conservada sin regla confirmada: extraño.';
pcReject(fn()=>$builder->build($bad,PublicationPreview::STORES),'Columna sin mapping no se omite silenciosamente');
$bad=$preview; $bad['category_metadata']['273']['attributes'][0]['FeedName']='Invalid/Tag';
$bad['rows'][0]['normalized_data']['attributes']['Invalid/Tag']='value';
pcReject(fn()=>$builder->build($bad,PublicationPreview::STORES),'FeedName inválido rechazado');
$bad=$preview; $bad['category_metadata']['273']['attributes'][0]['GroupName']='Specifications';
pcReject(fn()=>$builder->build($bad,PublicationPreview::STORES),'Grupo sin metadata de variación no se transforma');
echo $checks.' comprobaciones de preparación correctas. Sin HTTP, BD ni feeds.'.PHP_EOL;
