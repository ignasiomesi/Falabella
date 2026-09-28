<?php
declare(strict_types=1);
require_once __DIR__.'/publication_test_bootstrap.php';
require_once __DIR__.'/../src/PublicationPreview.php';
$checks=0;
function r2509Check(bool $ok,string $label):void {global $checks;if(!$ok)throw new RuntimeException($label);$checks++;echo 'OK: '.$label.PHP_EOL;}
function r2509Cell(string $ref,string $value):string {return '<c r="'.$ref.'" t="inlineStr"><is><t>'.htmlspecialchars($value,ENT_XML1|ENT_QUOTES,'UTF-8').'</t></is></c>';}
$headers=['A'=>'Nombre','B'=>'Descripción','C'=>'Marca','D'=>'Categoría primaria','E'=>'PriceFalabella','F'=>'QuantityFalabella',
    'G'=>'Condición del Producto','H'=>'Ancho del paquete','I'=>'Size #502','J'=>'SKU del vendedor #29',
    'K'=>'Encabezado dinámico sin traducción #987','L'=>'SKU Padre #3','M'=>'Largo del paquete','N'=>'Alto del paquete','O'=>'Peso del paquete'];
$sheet='<sheetData><row r="4">';foreach($headers as $col=>$h)$sheet.=r2509Cell($col.'4',$h);$sheet.='</row>';
$sizes=['XS','S','M','L','XL','XXL','XXS'];
foreach($sizes as $i=>$size){
    $n=$i+5;$sheet.='<row r="'.$n.'">';
    $values=['A'=>'Producto','B'=>'Descripción prueba','C'=>'Marca','D'=>'1','E'=>'100','F'=>'0','G'=>'Nuevo','H'=>'23',
        'I'=>$size,'J'=>'RIP-2509-'.$size,'K'=>'Valor permitido','L'=>'2509','M'=>'2.5','N'=>'33','O'=>'2.5'];
    foreach($values as $col=>$v)$sheet.=r2509Cell($col.$n,$v);$sheet.='</row>';
}
$sheet.='<row r="16">'.r2509Cell('L16',',').'</row></sheetData>';
$sheet.='<extLst><ext uri="{CCE6A557-97BC-4B89-ADB6-D9C93CAAB3DF}"><x14:dataValidations count="2">'
    .'<x14:dataValidation type="list"><x14:formula1><xm:f>Opciones!$E$2:$E660</xm:f></x14:formula1><xm:sqref>I5:I1000000 J5:J11</xm:sqref></x14:dataValidation>'
    .'<x14:dataValidation type="list"><x14:formula1><xm:f>Opciones!$J$2:$J14</xm:f></x14:formula1><xm:sqref>K5:K1000000</xm:sqref></x14:dataValidation>'
    .'</x14:dataValidations></ext></extLst>';
$client=new class {
    public bool $skuMetadata=true;
    public bool $nameOnly=false;
    public function getCategoryTree(array $a):array {return ['SuccessResponse'=>['Body'=>['Categories'=>['Category'=>['CategoryId'=>'1','Name'=>'Prueba','Children'=>[]]]]]];}
    public function getCategoryAttributes(array $a,string $id):array {
        global $sizes;
        $attrs=[['Name'=>'talla','FeedName'=>'Talla','isMandatory'=>'1','Options'=>['Option'=>array_map(fn($s)=>['Name'=>$s],$sizes)]],
            ['Name'=>'api_dynamic','FeedName'=>'DynamicAttribute','isMandatory'=>'1','Options'=>['Option'=>['Name'=>'Valor permitido']]]];
        if($this->skuMetadata)$attrs[]=['Name'=>$this->nameOnly?'seller_sku':'api_sku','FeedName'=>$this->nameOnly?'':'SellerSku','isMandatory'=>'1','Options'=>[]];
        return ['SuccessResponse'=>['Body'=>['Attribute'=>$attrs]]];
    }
    public function getPublicationProducts(array $a,array $skus,int $offset=0):array {return ['SuccessResponse'=>['Body'=>['Products'=>['Product'=>array_map(fn($s)=>['SellerSku'=>$s],$skus)]]]];}
};
$tmp=tempnam(sys_get_temp_dir(),'publication-2509-');
try {
    $zip=new ZipArchive();$zip->open($tmp,ZipArchive::OVERWRITE);
    $ns=' xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"';
    $zip->addFromString('xl/workbook.xml','<workbook'.$ns.' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Subir plantilla" sheetId="1" r:id="r1"/><sheet name="Opciones" sheetId="2" r:id="r2"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels','<Relationships><Relationship Id="r1" Target="worksheets/sheet1.xml"/><Relationship Id="r2" Target="worksheets/sheet2.xml"/></Relationships>');
    $zip->addFromString('xl/worksheets/sheet1.xml','<worksheet'.$ns.' xmlns:x14="http://schemas.microsoft.com/office/spreadsheetml/2009/9/main" xmlns:xm="http://schemas.microsoft.com/office/excel/2006/main">'.$sheet.'</worksheet>');
    $zip->addFromString('xl/worksheets/sheet2.xml','<worksheet'.$ns.'><sheetData><row r="1">'.r2509Cell('E1','Talla').r2509Cell('J1','DynamicAttribute').'</row><row r="2">'.r2509Cell('E2','XS').r2509Cell('J2','Valor permitido').'</row></sheetData></worksheet>');$zip->close();
    $parsed=PublicationSpreadsheetParser::parse($tmp,'2509.xlsx');
    r2509Check($parsed['header_row']===4 && $parsed['detected_sheet']==='Subir plantilla','Hoja y encabezados oficiales');
    r2509Check(count($parsed['rows'])===8 && $parsed['rows'][7]['row_number']===16 && $parsed['rows'][7]['cells'][11]===',','Fila accidental L16 conservada');
    foreach([8,9] as $col)r2509Check($parsed['detected_columns'][$col]['excel_validations'][0]['feed_name_candidate']==='Talla','Validación compartida detectada en columna '.$col);
    $accounts=array_map(fn($s)=>['name'=>$s],PublicationPreview::STORES);
    $run=fn()=>(new PublicationPreview($client,$accounts))->preview($parsed,'2509.xlsx');
    $result=$run();
    foreach(array_slice($result['rows'],0,7) as $i=>$row){
        r2509Check($row['valid'] && $row['errors']===[],'Fila '.($i+5).' sin ambigüedad Talla ni SellerSku ausente');
        r2509Check($row['normalized_data']['base']['SellerSku']==='RIP-2509-'.$sizes[$i] && $row['normalized_data']['attributes']['Talla']===$sizes[$i],'SKU y talla correctos fila '.($i+5));
    }
    $m=array_column($result['rows'][0]['attribute_mappings'],null,'column_index');
    r2509Check($m[9]['feed_name']==='SellerSku' && $m[9]['mapping_source']==='base_field','J SellerSku con prioridad base_field');
    r2509Check($m[8]['feed_name']==='Talla' && $m[8]['mapping_source']==='excel_validation','I Talla mantiene excel_validation');
    r2509Check($m[10]['feed_name']==='DynamicAttribute' && $m[10]['mapping_source']==='excel_validation' && $m[10]['option_valid']===true,'Otros atributos dinámicos siguen confirmados por API');
    r2509Check(!$result['rows'][7]['valid'] && $result['invalid_rows']===1,'Fila 16 sigue inválida y visible');
    $client->skuMetadata=false;$noMetadata=$run()['rows'][0];
    r2509Check($noMetadata['valid'] && $noMetadata['normalized_data']['base']['SellerSku']==='RIP-2509-XS','Sin metadata SellerSku permanece en base');
    r2509Check(count(array_filter($noMetadata['attribute_mappings'],fn($m)=>$m['feed_name']==='Talla'))===1,'Sin metadata base no usa validación incompatible');
    $client->skuMetadata=true;$client->nameOnly=true;
    r2509Check($run()['rows'][0]['valid'],'También reconoce significado base por Name de API');
    echo $checks.' comprobaciones regresión 2509 correctas. Sin HTTP ni BD.'.PHP_EOL;
} finally {unlink($tmp);}
