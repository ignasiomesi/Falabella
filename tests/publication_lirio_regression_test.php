<?php
declare(strict_types=1);
require_once __DIR__.'/publication_test_bootstrap.php';
require_once __DIR__.'/../src/PublicationPreview.php';
$checks=0;
function lirioCheck(bool $ok,string $label):void {global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
function lirioCell(string $ref,string $value):string {return '<c r="'.$ref.'" t="inlineStr"><is><t>'.htmlspecialchars($value,ENT_XML1|ENT_QUOTES,'UTF-8').'</t></is></c>';}
$headers=['A'=>'SellerSku','B'=>'Name','C'=>'Description','D'=>'Brand','E'=>'PrimaryCategory','F'=>'Price','G'=>'Stock','H'=>'ConditionType','I'=>'PackageWidth','J'=>'PackageLength','K'=>'PackageHeight','L'=>'PackageWeight','Y'=>'Design #506','Z'=>'CostumeStyle #475'];
$sheet='<sheetData><row r="4">';foreach($headers as $c=>$h)$sheet.=lirioCell($c.'4',$h);$sheet.='</row>';
foreach(['XS','S','M','L','XL','XXL','XXS'] as $i=>$size){
    $n=$i+5;$sheet.='<row r="'.$n.'">';
    foreach(['A'=>'RIP-LIRIO-1-'.$size,'B'=>'Producto','C'=>'Descripcion','D'=>'Marca','E'=>'2898','F'=>'100','G'=>'0','H'=>'Nuevo','I'=>'23','J'=>'2.5','K'=>'33','L'=>'2.5','Y'=>'Liso','Z'=>''] as $c=>$v)$sheet.=lirioCell($c.$n,$v);
    $sheet.='</row>';
}
$sheet.='</sheetData><dataValidations count="3">';
foreach(['Y6:Z6'=>'L','Y5 Y7:Y1000000'=>'L','Z5 Z7:Z1000000'=>'M'] as $range=>$col)$sheet.='<dataValidation type="list" sqref="'.$range.'"><formula1>Opciones!$'.$col.'$2:$'.$col.'47</formula1></dataValidation>';
$sheet.='</dataValidations>';
$client=new class {
    public string $styleName='estilo_de_vestuario';
    public function getCategoryTree(array $a):array{return ['SuccessResponse'=>['Body'=>['Categories'=>['Category'=>['CategoryId'=>'2898','Name'=>'Prueba','Children'=>[]]]]]];}
    public function getCategoryAttributes(array $a,string $id):array{return ['SuccessResponse'=>['Body'=>['Attribute'=>[
        ['Name'=>'diseno','FeedName'=>'Diseno','Options'=>['Option'=>['Name'=>'Liso']]],
        ['Name'=>$this->styleName,'FeedName'=>'EstiloDeVestuario','Options'=>['Option'=>['Name'=>'Casual']]],
    ]]]];}
    public function getPublicationProducts(array $a,array $skus,int $offset=0):array{return ['SuccessResponse'=>['Body'=>['Products'=>['Product'=>array_map(fn($s)=>['SellerSku'=>$s],$skus)]]]];}
};
$tmp=tempnam(sys_get_temp_dir(),'publication-lirio-');
try {
    $zip=new ZipArchive();$zip->open($tmp,ZipArchive::OVERWRITE);
    $ns=' xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"';
    $zip->addFromString('xl/workbook.xml','<workbook'.$ns.' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Subir plantilla" sheetId="1" r:id="r1"/><sheet name="Opciones" sheetId="2" r:id="r2"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels','<Relationships><Relationship Id="r1" Target="worksheets/sheet1.xml"/><Relationship Id="r2" Target="worksheets/sheet2.xml"/></Relationships>');
    $zip->addFromString('xl/worksheets/sheet1.xml','<worksheet'.$ns.'>'.$sheet.'</worksheet>');
    $zip->addFromString('xl/worksheets/sheet2.xml','<worksheet'.$ns.'><sheetData><row r="1">'.lirioCell('L1','Diseno').lirioCell('M1','EstiloDeVestuario').'</row></sheetData></worksheet>');$zip->close();
    $parsed=PublicationSpreadsheetParser::parse($tmp,'lirio.xlsx');
    $accounts=array_map(fn($s)=>['name'=>$s],PublicationPreview::STORES);
    $run=fn($p)=>(new PublicationPreview($client,$accounts))->preview($p,'lirio.xlsx');
    $result=$run($parsed);
    lirioCheck($result['header_row']===4 && $result['detected_sheet']==='Subir plantilla','Hoja y encabezados');
    lirioCheck($result['total_rows']===7 && $result['valid_rows']===7 && $result['invalid_rows']===0,'Siete filas validas');
    $row=$result['rows'][1];$m=array_column($row['attribute_mappings'],null,'column_index');
    lirioCheck($row['row_number']===6 && $row['seller_sku']==='RIP-LIRIO-1-S','Fila afectada');
    lirioCheck($m[24]['feed_name']==='Diseno' && $m[24]['value']==='Liso','Y resuelve Diseno');
    lirioCheck($m[25]['feed_name']==='EstiloDeVestuario' && $m[25]['value']==='' && $m[25]['mapping_source']==='excel_validation','Z conserva evidencia propia confirmada por API');
    lirioCheck($row['errors']===[] && $row['normalized_data']['attributes']['Diseno']==='Liso','Sin falso conflicto');
    lirioCheck(!isset($row['normalized_data']['attributes']['EstiloDeVestuario']),'No inventa valor de estilo');
    $direct=$parsed;$client->styleName='CostumeStyle';$direct['rows'][1]['cells'][25]='Casual';
    $r=$run($direct)['rows'][1];$m=array_column($r['attribute_mappings'],null,'column_index');
    lirioCheck($r['valid'] && $m[25]['feed_name']==='EstiloDeVestuario' && $m[25]['mapping_source']==='name','Header API prevalece sobre validacion transversal');
    $client->styleName='estilo_de_vestuario';
    $duplicate=$parsed;
    foreach($duplicate['detected_columns'] as &$column)if($column['index']===25){$column['original']='Diseno';$column['normalized']='diseno';$column['excel_validations']=[];}unset($column);
    lirioCheck($run($duplicate)['rows'][1]['valid'],'Segundo candidato vacio no genera ambiguedad');
    $duplicate['rows'][1]['cells'][24]='';$duplicate['rows'][1]['cells'][25]='Liso';
    $r=$run($duplicate)['rows'][1];
    lirioCheck($r['valid'] && $r['normalized_data']['attributes']['Diseno']==='Liso','Primer candidato vacio no pierde valor del segundo');
    $duplicate['rows'][1]['cells'][24]='Liso';$r=$run($duplicate)['rows'][1];
    lirioCheck(!$r['valid'] && in_array('Mapping ambiguo para Diseno: varias columnas coinciden.',$r['errors'],true),'Dos columnas informadas mantienen bloqueo incluso con mismo valor');
    echo $checks.' comprobaciones regresion LIRIO correctas. Sin HTTP ni BD.'.PHP_EOL;
} finally {unlink($tmp);}
