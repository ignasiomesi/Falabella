<?php
declare(strict_types=1);
require_once __DIR__.'/publication_test_bootstrap.php';
require_once __DIR__.'/../src/ProductCreateBuilder.php';

// Offline fixture: the real workbook's x14 V -> Opciones!J relationship.
// Real labels belong only to the fixture, never to production mapping rules.
$checks=0;
function r2217Check(bool $ok,string $message): void {
    global $checks;
    if (!$ok) throw new RuntimeException($message);
    $checks++; echo 'OK: '.$message.PHP_EOL;
}
function r2217Cell(string $ref,string $value): string {
    return '<c r="'.$ref.'" t="inlineStr"><is><t>'.htmlspecialchars($value,ENT_XML1|ENT_QUOTES,'UTF-8').'</t></is></c>';
}
function r2217Workbook(string $path,string $header,string $feed,string $value,bool $x14=true): void {
    $headers=['A'=>'SKU del vendedor #29','B'=>'Categoría primaria #1','C'=>'Nombre #39','D'=>'Descripción #53',
        'E'=>'Marca #26','F'=>'PriceFalabella','G'=>'QuantityFalabella','H'=>'Condición del Producto',
        'I'=>'Ancho del paquete','J'=>'Largo del paquete #33','K'=>'Alto del paquete','L'=>'Peso del paquete',
        'M'=>'SKU Padre','N'=>'Talla','V'=>$header];
    $rows='<row r="1">'.r2217Cell('A1','Instrucciones de carga').'</row><row r="4">';
    foreach ($headers as $col=>$label) $rows.=r2217Cell($col.'4',$label);
    $rows.='</row>';
    foreach (['XS','S','M','L','XL','XXL','XXXL'] as $i=>$size) {
        $n=$i+5;
        $values=['A'=>'RIP-2217-'.$size,'B'=>'2898 - Ropa / Blusas','C'=>'Prueba & ejemplo','D'=>'Descripción de prueba',
            'E'=>'Marca de prueba','F'=>'26790','G'=>'0','H'=>'Nuevo','I'=>'23','J'=>'2.5','K'=>'33','L'=>'2.5',
            'M'=>'2217','N'=>$size,'V'=>$value];
        $rows.='<row r="'.$n.'">';
        foreach ($values as $col=>$v) $rows.=r2217Cell($col.$n,$v);
        $rows.='</row>';
    }
    $validation=$x14
        ? '<extLst><ext uri="{CCE6A557-97BC-4B89-ADB6-D9C93CAAB3DF}"><x14:dataValidations count="1"><x14:dataValidation type="list"><x14:formula1><xm:f>Opciones!$J$2:$J14</xm:f></x14:formula1><xm:sqref>V5:V1000000</xm:sqref></x14:dataValidation></x14:dataValidations></ext></extLst>'
        : '<dataValidations count="1"><dataValidation type="list" sqref="V5:V1000000"><formula1>\'Opciones\'!$J$2:$J14</formula1></dataValidation></dataValidations>';
    $ns=' xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"';
    $zip=new ZipArchive();
    if ($zip->open($path,ZipArchive::OVERWRITE)!==true) throw new RuntimeException('No se pudo crear fixture');
    $zip->addFromString('xl/workbook.xml','<workbook'.$ns.' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Subir plantilla" sheetId="1" r:id="r1"/><sheet name="Opciones" sheetId="2" r:id="r2"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels','<Relationships><Relationship Id="r1" Target="worksheets/sheet1.xml"/><Relationship Id="r2" Target="worksheets/sheet2.xml"/></Relationships>');
    $zip->addFromString('xl/worksheets/sheet1.xml','<worksheet'.$ns.' xmlns:x14="http://schemas.microsoft.com/office/spreadsheetml/2009/9/main" xmlns:xm="http://schemas.microsoft.com/office/excel/2006/main"><sheetData>'.$rows.'</sheetData>'.$validation.'</worksheet>');
    $zip->addFromString('xl/worksheets/sheet2.xml','<worksheet'.$ns.'><sheetData><row r="1">'.r2217Cell('J1',$feed).'</row><row r="2">'.r2217Cell('J2',$value).'</row></sheetData></worksheet>');
    $zip->close();
}
$client=new class {
    public string $feed='TipoDeCamisaBlusaPoloCamiseta';
    public string $option='Blusas';
    public array $limits=[];
    public int $attributeCalls=0;
    public function getCategoryTree(array $a): array { return ['SuccessResponse'=>['Body'=>['Categories'=>['Category'=>['CategoryId'=>'2898','Name'=>'Blusas','Children'=>[]]]]]]; }
    public function getCategoryAttributes(array $a,string $category): array {
        if ($category!=='2898') throw new RuntimeException('Categoría incorrecta');
        $this->attributeCalls++;
        $attrs=[['Name'=>'tipo_de_camisa_blusa_polo_camiseta','Label'=>'Tipo','FeedName'=>$this->feed,
            'GlobalIdentifier'=>'ATT0000001387','isMandatory'=>'1','InputType'=>'dropdown','AttributeType'=>'option',
            'GroupName'=>'Product Specifications','Options'=>['Option'=>['Name'=>$this->option]]],
            ['Name'=>'talla','FeedName'=>'Talla','GroupName'=>'Variation','IsGlobalAttribute'=>'0','Options'=>[]]];
        foreach (['PackageLength','PackageWidth','PackageHeight','PackageWeight'] as $field) $attrs[]=
            ['Name'=>$field,'FeedName'=>$field,'InputType'=>'numberfield','AttributeType'=>'value','MaxLength'=>'6','Options'=>[]]+$this->limits;
        return ['SuccessResponse'=>['Body'=>['Attribute'=>$attrs]]];
    }
    public function getPublicationProducts(array $a,array $skus,int $offset=0): array {
        return ['SuccessResponse'=>['Body'=>['Products'=>['Product'=>array_map(fn($s)=>['SellerSku'=>$s],$skus)]]]];
    }
};
$accounts=array_map(fn($s)=>['name'=>$s],PublicationPreview::STORES);
$preview=fn($p)=>(new PublicationPreview($client,$accounts))->preview($p,'fixture-2217.xlsx');
$tmp=tempnam(sys_get_temp_dir(),'publication-2217-');
try {
    r2217Workbook($tmp,'Shirt/Blouse/Polo/ShirtType #498',$client->feed,'Blusas');
    $parsed=PublicationSpreadsheetParser::parse($tmp,'fixture.xlsx');
    r2217Check($parsed['detected_sheet']==='Subir plantilla' && $parsed['header_row']===4,'Hoja de carga y encabezados fila 4');
    r2217Check(count($parsed['rows'])===7,'Siete productos; hoja Opciones excluida');
    $column=$parsed['detected_columns'][21]; $link=$column['excel_validations'][0];
    r2217Check($column['original']==='Shirt/Blouse/Polo/ShirtType #498','Encabezado original conservado');
    r2217Check($link['options_range']==='Opciones!$J$2:$J14' && $link['applies_to']==='V5:V1000000','Referencia x14 y rango de aplicación');
    r2217Check($link['feed_name_candidate']===$client->feed,'Candidato extraído de Opciones!J1');
    $result=$preview($parsed); $row=$result['rows'][0];
    r2217Check($result['invalid_rows']===0 && $result['valid_rows']===7,'Cero errores de contenido en siete filas');
    r2217Check($client->attributeCalls===1 && $result['detected_categories']===['2898'],'Categoría 2898 consultada una sola vez');
    $mapping=array_values(array_filter($row['attribute_mappings'],fn($m)=>$m['feed_name']===$client->feed))[0];
    r2217Check($mapping['mapping_source']==='excel_validation','Origen excel_validation');
    r2217Check($mapping['mandatory'] && $mapping['option_valid']===true && $mapping['value']==='Blusas','Obligatorio presente y opción confirmada por API');
    r2217Check(!str_contains(implode('|',$row['errors']),'Atributo obligatorio ausente'),'Sin falso obligatorio ausente');
    foreach (['PackageLength'=>'2.5','PackageWidth'=>'23','PackageHeight'=>'33','PackageWeight'=>'2.5'] as $key=>$value)
        r2217Check($row['normalized_data']['base'][$key]===$value,$key.' normalizado sin truncar');
    $builder=new ProductCreateBuilder(['status'=>'active','operators'=>array_fill_keys(PublicationPreview::STORES,'facl')]);
    $built=$builder->build($result,PublicationPreview::STORES);
    $dom=new DOMDocument(); r2217Check($dom->loadXML($built['xml'],LIBXML_NONET),'XML válido con DOMDocument');
    $xpath=new DOMXPath($dom);
    r2217Check($xpath->query('/Request/Product/ProductData/PackageLength[text()="2.5"]')->length===7 && str_contains($built['xml'],'<PackageLength>2.5</PackageLength>'),'XML conserva PackageLength 2.5 en siete productos');
    r2217Check($xpath->query('/Request/Product/ProductData/PackageWeight[text()="2.5"]')->length===7,'XML conserva PackageWeight 2.5');
    r2217Check($xpath->query('/Request/Product/ProductData/'.$client->feed.'[text()="Blusas"]')->length===7,'Atributo confirmado dentro de ProductData');
    r2217Check($xpath->query('/Request/Product/ParentSku[text()="RIP-2217-XS"]')->length===7,'ParentSku transformado por grupo');
    r2217Check(str_contains($built['xml'],'Prueba &amp; ejemplo'),'Caracteres XML escapados');
    foreach (PublicationPreview::STORES as $store) r2217Check($built['store_readiness'][$store]['creation_blocked'] && $built['store_readiness'][$store]['existing_sku_count']===7,$store.': siete SKU existentes bloquean creación');
    $client->option='Otra opción vigente';
    r2217Check(str_contains(implode('|',$preview($parsed)['rows'][0]['errors']),'opción no permitida'),'Excel no sustituye opciones vigentes de API');
    $client->option='Blusas'; $client->feed='OtroAtributo';
    $missing=$preview($parsed)['rows'][0];
    r2217Check(!isset($missing['normalized_data']['attributes']['TipoDeCamisaBlusaPoloCamiseta']) && str_contains(implode('|',$missing['errors']),'Atributo obligatorio ausente'),'Candidato no confirmado por API no se mapea');
    $client->feed='TipoDeCamisaBlusaPoloCamiseta';
    foreach (['0','-2.5'] as $bad) {
        $changed=$parsed; $changed['rows'][0]['cells'][9]=$bad;
        r2217Check(str_contains(implode('|',$preview($changed)['rows'][0]['errors']),'numérico positivo'),'Dimensión no positiva rechazada: '.$bad);
    }
    $changed=$parsed; $changed['rows'][0]['cells'][6]='0.5';
    r2217Check(str_contains(implode('|',$preview($changed)['rows'][0]['errors']),'Stock: debe ser entero'),'Stock mantiene regla de entero');
    $client->limits=['MaxValue'=>'2'];
    r2217Check(str_contains(implode('|',$preview($parsed)['rows'][0]['errors']),'MaxValue'),'Límite API numérico aplicado');
    $client->limits=[];
    $changed=$parsed; $changed['detected_columns'][21]['excel_validations'][0]['first_row']=6;
    r2217Check(str_contains(implode('|',$preview($changed)['rows'][0]['errors']),'Atributo obligatorio ausente'),'Validación no aplicada fuera de su rango');
    // Changing all three identifiers proves mapping does not depend on #498 or its vocabulary.
    $client->feed='AtributoDinamicoPrueba'; $client->option='Valor nuevo';
    r2217Workbook($tmp,'Encabezado sin traducción #987654',$client->feed,$client->option,false);
    $generic=$preview(PublicationSpreadsheetParser::parse($tmp,'generic.xlsx'));
    r2217Check($generic['invalid_rows']===0 && $generic['rows'][0]['normalized_data']['attributes'][$client->feed]===$client->option,'Validación OOXML estándar funciona con encabezado, sufijo, FeedName y valor distintos');
    echo $checks.' comprobaciones regresión 2217 correctas.'.PHP_EOL;
} finally { unlink($tmp); }
