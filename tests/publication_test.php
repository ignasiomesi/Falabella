<?php
declare(strict_types=1);
require_once __DIR__.'/publication_test_bootstrap.php';
require_once __DIR__.'/../src/PublicationPreview.php';
require_once __DIR__.'/../src/FalabellaClient.php';

$checks=0;
function check(bool $ok,string $name): void { global $checks; if (!$ok) throw new RuntimeException('FAIL: '.$name); $checks++; echo "OK: {$name}\n"; }
function rejects(callable $fn,string $name): void { try { $fn(); } catch (InvalidArgumentException $e) { check(true,$name); return; } check(false,$name); }
function has(array $row,string $text,string $kind='errors'): bool { return str_contains(implode(' | ',$row[$kind]),$text); }
function csvFixture(string $path,array $rows): void {
    $file=fopen($path,'w'); fputcsv($file,['Información de plantilla'],';','"','');
    fputcsv($file,array_keys($rows[0]),';','"','');
    foreach ($rows as $row) fputcsv($file,array_values($row),';','"',''); fclose($file);
}
final class FakePublicationClient {
    public function getPublicationDeletedProducts(array $account,int $offset=0): array {
        return ['SuccessResponse'=>['Body'=>['Products'=>[]]]];
    }
    public array $calls=[];
    public bool $failProducts=false;
    public bool $failTree=false;
    public function getCategoryTree(array $account): array {
        if ($this->failTree) throw new RuntimeException('secret-signature');
        return ['SuccessResponse'=>['Body'=>['Categories'=>['Category'=>[
            ['CategoryId'=>'1','Name'=>'Uno','Children'=>[]], ['CategoryId'=>'2','Name'=>'Dos','Children'=>[]],
            ['CategoryId'=>'3','Name'=>'Intermedia','Children'=>['Category'=>['CategoryId'=>'4','Name'=>'Hoja','Children'=>[]]]],
        ]]]]];
    }
    public function getCategoryAttributes(array $account,string $category): array {
        $this->calls[$category]=($this->calls[$category]??0)+1;
        if ($category==='999') return ['ErrorResponse'=>['Head'=>['ErrorMessage'=>'secret-signature']]];
        return ['SuccessResponse'=>['Body'=>['Attribute'=>[
            ['Name'=>'material','Label'=>'Material especial','FeedName'=>'MaterialEspecial','isMandatory'=>'1','AttributeType'=>'option','Options'=>['Option'=>[['Name'=>'Algodón'],['Name'=>'Lino']]]],
            ['Name'=>'extra','Label'=>'Dato extra','FeedName'=>'Extra','isMandatory'=>'0','Options'=>[]],
            ['Name'=>'tamano','Label'=>'Tamaño','FeedName'=>'Tamano','isMandatory'=>'0','GroupName'=>'Variation','IsGlobalAttribute'=>'0','Options'=>[]],
        ]]]];
    }
    public function getPublicationProducts(array $account,array $skus,int $offset=0): array {
        if ($this->failProducts) return ['ErrorResponse'=>['message'=>'secret-signature']];
        $products=[];
        foreach ($skus as $sku) if ($sku==='EXISTE3' || ($sku==='EXISTE1' && $account['name']==='CrazyFamily')) $products[]=['SellerSku'=>$sku];
        return ['SuccessResponse'=>['Body'=>['Products'=>$products?['Product'=>count($products)===1?$products[0]:$products]:[]]]];
    }
}
$accounts=array_map(static fn($name)=>['name'=>$name],PublicationPreview::STORES);
$tmp=tempnam(sys_get_temp_dir(),'publication-test-');
try {
    file_put_contents($tmp,'not a spreadsheet');
    rejects(fn()=>PublicationSpreadsheetParser::parse($tmp,'bad.xls'),'XLS rechazado');
    rejects(fn()=>PublicationSpreadsheetParser::parse($tmp,'bad.xlsx'),'XLSX corrupto no se interpreta como CSV');
    rejects(fn()=>PublicationSpreadsheetParser::parse($tmp,'bad.csv'),'Archivo sin encabezados reconocido como inválido');
    $base=['SKU del vendedor #29'=>'NUEVO','Categoría primaria #1'=>'1','Nombre #39'=>'Producto',
        'Description'=>'Descripción válida','Brand'=>'Marca de prueba','Price'=>'12000','Stock'=>'3','Status'=>'active',
        'ConditionType'=>'Nuevo','PackageHeight'=>'10','PackageWidth'=>'10','PackageLength'=>'10','PackageWeight'=>'0.5',
        'OperatorCode'=>'facl','Material especial #77'=>'Algodón','Dato extra'=>'Conservar','ParentSku'=>'','Tamaño'=>'','Desconocido'=>'Dato'];
    $rows=[$base];
    foreach ([['SKU del vendedor #29'=>''],['SKU del vendedor #29'=>'DUP'],['SKU del vendedor #29'=>'DUP'],
        ['SKU del vendedor #29'=>'SINCAT','Categoría primaria #1'=>''],
        ['SKU del vendedor #29'=>'DOS','Categoría primaria #1'=>'Dos'],
        ['SKU del vendedor #29'=>'SINATR','Material especial #77'=>''],
        ['SKU del vendedor #29'=>'MALATR','Material especial #77'=>'Plástico'],
        ['SKU del vendedor #29'=>'EXISTE1'],['SKU del vendedor #29'=>'EXISTE3'],
        ['SKU del vendedor #29'=>'INVALIDCAT','Categoría primaria #1'=>'999'],
        ['SKU del vendedor #29'=>'PARENTCAT','Categoría primaria #1'=>'3']] as $changes) $rows[]=array_replace($base,$changes);
    csvFixture($tmp,$rows);
    $parsed=PublicationSpreadsheetParser::parse($tmp,'express.csv');
    check($parsed['header_row']===2,'Encabezados CSV fuera de fila 1');
    check($parsed['detected_columns'][0]['original']==='SKU del vendedor #29','Encabezado original conservado');
    $client=new FakePublicationClient();
    $result=(new PublicationPreview($client,$accounts))->preview($parsed,'express.csv');
    check($result['rows'][0]['valid'],'Fila completa válida');
    check(has($result['rows'][1],'SellerSku: campo obligatorio'),'SKU vacío');
    check(has($result['rows'][2],'duplicado') && has($result['rows'][3],'duplicado'),'Todos los duplicados marcados');
    check(has($result['rows'][4],'categoría vacía'),'Categoría vacía');
    check($result['rows'][5]['category']==='2','Nombre de categoría resuelto dinámicamente');
    check(has($result['rows'][6],'Atributo obligatorio ausente'),'Atributo obligatorio ausente');
    check(has($result['rows'][7],'opción no permitida'),'Opción inválida');
    check($result['rows'][8]['store_checks']['CrazyFamily']['status']==='existente' && $result['rows'][8]['store_checks']['Abizi']['status']==='disponible','SKU existente en una tienda');
    check(count(array_filter($result['rows'][9]['store_checks'],fn($v)=>$v['status']==='existente'))===3,'SKU existente en tres tiendas');
    check(has($result['rows'][10],'GetCategoryAttributes'),'Categoría rechazada por API');
    check(has($result['rows'][11],'último nivel'),'Categoría intermedia rechazada');
    check($client->calls['1']===1 && $client->calls['2']===1,'Caché por categoría durante carga');
    check($result['rows'][0]['normalized_data']['attributes']['Extra']==='Conservar','Opcionales conservados');
    check(has($result['rows'][0],'Desconocido','warnings'),'Columnas adicionales conservadas con advertencia');
    check(!str_contains(json_encode($result),'secret-signature'),'No se filtran errores sensibles');
    $client->failProducts=true;
    $failed=(new PublicationPreview($client,$accounts))->preview($parsed,'test.csv');
    check($failed['rows'][0]['store_checks']['CrazyFamily']['status']==='no_comprobado','Fallo de consulta nunca significa disponible');
    $client->failTree=true;
    $failed=(new PublicationPreview($client,$accounts))->preview($parsed,'test.csv');
    check(has($failed['rows'][0],'GetCategoryTree'),'Fallo del árbol marca error');
    $client->failTree=false;
    $variants=[array_replace($base,['SKU del vendedor #29'=>'PADRE','ParentSku'=>'PADRE','Tamaño'=>'M']),array_replace($base,['SKU del vendedor #29'=>'HIJO','ParentSku'=>'PADRE','Tamaño'=>'M','Categoría primaria #1'=>'2'])];
    csvFixture($tmp,$variants);
    $groups=(new PublicationPreview($client,$accounts))->preview(PublicationSpreadsheetParser::parse($tmp,'full.csv'),'full.csv');
    check(has($groups['rows'][0],'mezcla categorías'),'Grupo mezcla categorías');
    check(has($groups['rows'][0],'variación duplicada'),'Combinación de variantes duplicada');
    foreach (['Name','Description','Brand','Price','Stock','ConditionType','PackageHeight','PackageWidth','PackageLength','PackageWeight'] as $field) {
        $header=$field==='Name'?'Nombre #39':$field;
        csvFixture($tmp,[array_replace($base,[$header=>''])]);
        $missing=(new PublicationPreview($client,$accounts))->preview(PublicationSpreadsheetParser::parse($tmp,'missing.csv'),'missing.csv');
        check(has($missing['rows'][0],$field.':'),'Base obligatorio: '.$field);
    }
    $withoutIntegrationFields=$base;
    unset($withoutIntegrationFields['Status'],$withoutIntegrationFields['OperatorCode']);
    csvFixture($tmp,[$withoutIntegrationFields]);
    $integration=(new PublicationPreview($client,$accounts))->preview(PublicationSpreadsheetParser::parse($tmp,'sellercenter.csv'),'sellercenter.csv');
    check($integration['rows'][0]['valid'] && has($integration['rows'][0],'Status será definido','warnings'),'Status ausente es responsabilidad de integración');
    check(!isset($integration['rows'][0]['normalized_data']['base']['OperatorCode']) && has($integration['rows'][0],'OperatorCode se resolverá','warnings'),'OperatorCode ausente no se inventa ni se exige');
    csvFixture($tmp,[array_replace($base,['Stock'=>'2.5','Price'=>'1,000','Status'=>'inventado','SpecialPrice'=>'100'])]);
    $formats=(new PublicationPreview($client,$accounts))->preview(PublicationSpreadsheetParser::parse($tmp,'format.csv'),'format.csv');
    check(has($formats['rows'][0],'Stock: debe ser entero') && has($formats['rows'][0],'Price: formato') && has($formats['rows'][0],'Status: debe ser'),'Tipos base y estado');
    check(has($formats['rows'][0],'SpecialFromDate: requerido') && has($formats['rows'][0],'SpecialToDate: requerido'),'Oferta incompleta');

    // Construct a workbook with an auxiliary first sheet and a nonstandard relationship target.
    $zip=new ZipArchive(); $zip->open($tmp,ZipArchive::OVERWRITE);
    $zip->addFromString('xl/workbook.xml','<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Ayuda" sheetId="1" r:id="r1"/><sheet name="Subir plantilla" sheetId="2" r:id="r2"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels','<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="r1" Target="worksheets/help.xml"/><Relationship Id="r2" Target="worksheets/upload.xml"/></Relationships>');
    $zip->addFromString('xl/worksheets/help.xml','<worksheet><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>Instrucciones</t></is></c></row></sheetData></worksheet>');
    $zip->addFromString('xl/sharedStrings.xml','<sst><si><r><t>Nombre</t></r><r><t> #39</t></r></si></sst>');
    $sheet='<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>Completar normalmente</t></is></c></row><row r="5"><c r="A5" t="inlineStr"><is><t>SKU del vendedor #29</t></is></c><c r="C5" t="inlineStr"><is><t>Categoría primaria #1</t></is></c><c r="D5" t="s"><v>0</v></c><c r="E5" t="inlineStr"><is><t>Extra #12</t></is></c><c r="F5" t="inlineStr"><is><t>Extra #12</t></is></c></row><row r="8"><c r="A8" t="inlineStr"><is><t>00123</t></is></c><c r="C8"><v>1</v></c><c r="D8" t="inlineStr"><is><r><t>Producto </t></r><r><t>rico</t></r></is></c><c r="E8"><v>42</v></c><c r="F8"><v>43</v></c></row></sheetData></worksheet>';
    $zip->addFromString('xl/worksheets/upload.xml',$sheet); $zip->close();
    $xlsx=PublicationSpreadsheetParser::parse($tmp,'official.xlsx');
    check($xlsx['detected_sheet']==='Subir plantilla' && $xlsx['header_row']===5,'Hoja útil por relaciones y encabezados en fila 5');
    check($xlsx['rows'][0]['row_number']===8 && $xlsx['rows'][0]['cells'][0]==='00123','Filas reales, huecos y ceros iniciales conservados');
    check($xlsx['detected_columns'][3]['original']==='Nombre #39' && $xlsx['rows'][0]['cells'][3]==='Producto rico','Shared strings y rich inline strings');
    check(count($xlsx['detected_columns'])===6 && $xlsx['rows'][0]['cells'][5]==='43','Columnas vacías y encabezados duplicados preservados');
    $zip->open($tmp); $zip->addFromString('xl/worksheets/upload.xml','<broken'); $zip->close();
    rejects(fn()=>PublicationSpreadsheetParser::parse($tmp,'broken.xlsx'),'XML corrupto rechazado');
    $zip->open($tmp); $zip->addFromString('xl/worksheets/upload.xml','<!DOCTYPE x [<!ENTITY x SYSTEM "file:///etc/passwd">]><worksheet/>'); $zip->close();
    rejects(fn()=>PublicationSpreadsheetParser::parse($tmp,'entity.xlsx'),'Entidades XML rechazadas');
    // Read-only action signing is tested without transport or credentials.
    $signer=new FalabellaClient('https://example.invalid/?','1.0',100);
    parse_str(parse_url($signer->buildSignedUrl('GetCategoryAttributes',['PrimaryCategory'=>'1'],'test','fake-key'),PHP_URL_QUERY),$params);
    $signature=$params['Signature']; unset($params['Signature']); ksort($params);
    check(hash_equals(hash_hmac('sha256',http_build_query($params,'','&',PHP_QUERY_RFC3986),'fake-key'),$signature),'Firma HMAC existente reutilizable');
    echo "\n{$checks} comprobaciones correctas. Sin red, BD ni feeds.\n";
} finally { unlink($tmp); }
