<?php
declare(strict_types=1);
require_once __DIR__.'/publication_test_bootstrap.php';
require_once __DIR__.'/../src/PublicationPreview.php';

// Synthetic workbook reflecting FB-RIP-913's layout. No real product data or network.
$checks=0;
function scCheck(bool $condition,string $message): void {
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    echo 'OK: '.$message.PHP_EOL; $checks++;
}
function scColumn(int $index): string {
    $result='';
    do { $result=chr(65+$index%26).$result; $index=intdiv($index,26)-1; } while ($index>=0);
    return $result;
}
$headers=['SKU del vendedor #29','Categoría primaria #1','Nombre #39','Descripción #53','Marca #26',
    'PriceFalabella #52','QuantityFalabella #25','SalePriceFalabella #18','SaleStartDateFalabella #45','SaleEndDateFalabella #31',
    'Condición del Producto #22','Ancho del paquete #60','Largo del paquete #33','Alto del paquete #47','Peso del paquete #8',
    'Código de barras #56','SKU Padre #3','Garantía del vendedor #9','PackagePieces #609795','Imagen principal #IM1',
    'Imagen2 #IM2','Imagen3 #IM3','Imagen4 #IM4','Imagen5 #IM5','Imagen6 #IM6','Imagen7 #IM7','Imagen8 #IM8',
    'BasicColor #517','Color #468','Size #502','FitPrendaSuperior #292985','CostumeGenre #487','SleevesLength #472',
    'MaterialDeVestuario #454','Jacket/VestType #485','Composition #420','Design #506','ModelMeasures #422','ClaspType #461','CollarType #479'];
$values=['SC-XS','273 - Ropa y accesorios / Prendas de vestir / Prueba','Producto de prueba','Descripción de prueba','GENERICO',
    '30290','0','27290','46245','46295','Nuevo','22','33','4','0.461','0001234567890','913','6 meses','1'];
foreach (range(1,8) as $i) $values[]='https://example.invalid/image'.$i.'.jpg';
$values=array_merge($values,['Fucsia','Fucsia','XS','Regular fit','Mujer','Manga larga','Microfibra','Polerones','100% microfibra','Liso','33x22x4','Cierre metálico','Alto']);
$xml='<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>Instrucciones</t></is></c></row>';
foreach ([4=>$headers,5=>$values] as $number=>$cells) {
    $xml.='<row r="'.$number.'">';
    foreach ($cells as $i=>$value) {
        $ref=scColumn($i).$number;
        if ($number===5 && in_array($i,[5,6,8,9],true)) $xml.='<c r="'.$ref.'" s="'.(in_array($i,[8,9],true)?'1':'0').'"><v>'.$value.'</v></c>';
        else $xml.='<c r="'.$ref.'" t="inlineStr"><is><t>'.htmlspecialchars($value,ENT_XML1|ENT_QUOTES,'UTF-8').'</t></is></c>';
    }
    $xml.='</row>';
}
$xml.='</sheetData></worksheet>';
$tmp=tempnam(sys_get_temp_dir(),'sc-regression-');
try {
    $zip=new ZipArchive(); $zip->open($tmp,ZipArchive::OVERWRITE);
    $book='<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><workbookPr date1904="0"/><sheets><sheet name="Subir plantilla" sheetId="1" r:id="r1"/></sheets></workbook>';
    $styles='<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts><numFmt numFmtId="164" formatCode="yyyy\-mm\-dd\ hh:mm:ss"/></numFmts><cellXfs><xf numFmtId="0"/><xf numFmtId="164"/></cellXfs></styleSheet>';
    $zip->addFromString('xl/workbook.xml',$book);
    $zip->addFromString('xl/_rels/workbook.xml.rels','<Relationships><Relationship Id="r1" Target="worksheets/sheet1.xml"/></Relationships>');
    $zip->addFromString('xl/styles.xml',$styles); $zip->addFromString('xl/worksheets/sheet1.xml',$xml); $zip->close();
    $parsed=PublicationSpreadsheetParser::parse($tmp,'official.xlsx');
    scCheck($parsed['detected_sheet']==='Subir plantilla' && $parsed['header_row']===4,'Hoja y fila oficial');
    scCheck($parsed['rows'][0]['cells'][8]==='2026-08-11 00:00:00' && $parsed['rows'][0]['cells'][9]==='2026-09-30 00:00:00','Fechas por formato numérico XLSX');
    scCheck($parsed['rows'][0]['cells'][5]==='30290' && $parsed['rows'][0]['cells'][6]==='0','Precio y stock no se convierten a fecha');
    scCheck($parsed['detected_columns'][19]['original']==='Imagen principal #IM1' && $parsed['detected_columns'][19]['base_field']==='MainImage','Imagen #IM1 conserva encabezado');
    $client=new class {
        public array $calls=[];
        public function getCategoryTree(array $account): array { return ['SuccessResponse'=>['Body'=>['Categories'=>['Category'=>[
            ['CategoryId'=>'273','Name'=>'Prueba','Children'=>[]], ['CategoryId'=>'274','Name'=>'999','Children'=>[]],
        ]]]]]; }
        public function getCategoryAttributes(array $account,string $category): array {
            $this->calls[]=$category;
            $attributes=[];
            foreach (['BasicColor'=>'ColorBasico','Size'=>'Talla','CostumeGenre'=>'GeneroDeVestuario','SleevesLength'=>'LargoDeMangas',
                'Jacket/VestType'=>'TipoDeChaquetaChaleco','Composition'=>'Composicion','Design'=>'Diseno','ModelMeasures'=>'MedidasDelModelo',
                'ClaspType'=>'TipoDeCierre','CollarType'=>'TipoDeCuello','Color'=>'Color','FitPrendaSuperior'=>'FitPrendaSuperior',
                'MaterialDeVestuario'=>'MaterialDeVestuario','PackagePieces'=>'PackagePieces','PrimaryCategory'=>'PrimaryCategory',
                'PriceFalabella'=>'PriceFalabella','QuantityFalabella'=>'QuantityFalabella','Status'=>'Status','OperatorCode'=>'OperatorCode'] as $source=>$target) {
                $attributes[]=['Name'=>'api_'.$target,'FeedName'=>$target,'Label'=>'Etiqueta '.$target,'isMandatory'=>'1',
                    'InputType'=>in_array($target,['PrimaryCategory','PriceFalabella','QuantityFalabella'],true)?'numberfield':'textfield','Options'=>[]];
            }
            return ['SuccessResponse'=>['Body'=>['Attribute'=>$attributes]]];
        }
        public function getPublicationProducts(array $account,array $skus,int $offset=0): array {
            return ['SuccessResponse'=>['Body'=>['Products'=>['Product'=>array_map(fn($sku)=>['SellerSku'=>$sku],$skus)]]]];
        }
    };
    $accounts=array_map(fn($name)=>['name'=>$name],PublicationPreview::STORES);
    $result=(new PublicationPreview($client,$accounts))->preview($parsed,'official.xlsx');
    $row=$result['rows'][0];
    scCheck($row['valid'] && $row['errors']===[],'Plantilla Seller Center sin errores de integración falsos');
    scCheck($client->calls===['273'] && $row['category']==='273' && $row['normalized_data']['base']['PrimaryCategory']==='273','Prefijo de categoría usado en consulta y datos normalizados');
    scCheck($row['normalized_data']['base']['Price']==='30290' && $row['normalized_data']['base']['Stock']==='0','Campos PriceFalabella y QuantityFalabella');
    scCheck(!array_key_exists('Status',$row['normalized_data']['base']) && !array_key_exists('OperatorCode',$row['normalized_data']['base']),'No se inventan campos de integración');
    scCheck(!str_contains(implode('|',$row['errors']),'ausente: Status') && !str_contains(implode('|',$row['errors']),'ausente: OperatorCode'),'La obligatoriedad API no exige columnas técnicas en Excel');
    scCheck($row['normalized_data']['base']['ParentSku']==='913','ParentSku permanece sin transformar');
    scCheck($row['normalized_data']['base']['ProductId']==='0001234567890','Código de barras conserva ceros');
    foreach (['ColorBasico','Talla','GeneroDeVestuario','LargoDeMangas','TipoDeChaquetaChaleco','Composicion','Diseno','MedidasDelModelo','TipoDeCierre','TipoDeCuello'] as $field) scCheck(isset($row['normalized_data']['attributes'][$field]),'Traducción confirmada por API: '.$field);
    scCheck(!str_contains(implode('|',$row['warnings']),'Columna conservada sin regla'),'Ninguna columna oficial informada queda desconocida');
    scCheck(count(array_filter($row['store_checks'],fn($s)=>$s['status']==='existente'))===3,'Existente en tres tiendas');
    $unknownCategory=$parsed;
    $unknownCategory['rows'][0]['cells'][1]='999 - Categoría inexistente';
    $unknownResult=(new PublicationPreview($client,$accounts))->preview($unknownCategory,'unknown.xlsx');
    scCheck(str_contains(implode('|',$unknownResult['rows'][0]['errors']),'Categoría desconocida'),'ID inicial desconocido no se resuelve como nombre numérico de otra categoría');
    // Without category confirmation the same vocabulary must not fabricate attributes.
    $minimal=new class {
        public function getCategoryTree(array $a): array { return ['SuccessResponse'=>['Body'=>['Categories'=>['Category'=>['CategoryId'=>'273','Name'=>'Prueba','Children'=>[]]]]]]; }
        public function getCategoryAttributes(array $a,string $id): array { return ['SuccessResponse'=>['Body'=>['Attribute'=>['Name'=>'Name','isMandatory'=>'1','Options'=>[]]]]]; }
        public function getPublicationProducts(array $a,array $skus,int $offset=0): array { return ['SuccessResponse'=>['Body'=>['Products'=>[]]]]; }
    };
    $unconfirmed=(new PublicationPreview($minimal,$accounts))->preview($parsed,'unconfirmed.xlsx');
    scCheck(!isset($unconfirmed['rows'][0]['normalized_data']['attributes']['GeneroDeVestuario']) && str_contains(implode('|',$unconfirmed['rows'][0]['warnings']),'CostumeGenre'),'Traducción no inventa atributos ausentes de la API');
    scCheck(PublicationSpreadsheetParser::excelDate('46245.5')==='2026-08-11 12:00:00','Fracción de fecha conserva hora');
    scCheck(PublicationSpreadsheetParser::excelDate('0',true)==='1904-01-01 00:00:00','Época 1904');
    scCheck(PublicationSpreadsheetParser::excelDate('1')==='1900-01-01 00:00:00' && PublicationSpreadsheetParser::excelDate('61')==='1900-03-01 00:00:00','Borde del calendario 1900');
    scCheck(str_starts_with(PublicationSpreadsheetParser::excelDate('60'),'[CELDA NO VALIDABLE:'),'No se inventa 29 febrero 1900');
    $zip->open($tmp); $zip->addFromString('xl/workbook.xml',str_replace('date1904="0"','date1904="1"',$book)); $zip->close();
    $mac=PublicationSpreadsheetParser::parse($tmp,'mac.xlsx');
    scCheck($mac['rows'][0]['cells'][8]===PublicationSpreadsheetParser::excelDate('46245',true),'Bandera date1904 leída del libro');
    $zip->open($tmp); $zip->addFromString('xl/workbook.xml',$book);
    $zip->addFromString('xl/worksheets/sheet1.xml',str_replace('<c r="I5" s="1"><v>46245</v></c>','<c r="I5" t="inlineStr"><is><t>2026-08-11 00:00:00</t></is></c>',$xml)); $zip->close();
    scCheck(PublicationSpreadsheetParser::parse($tmp,'textdate.xlsx')['rows'][0]['cells'][8]==='2026-08-11 00:00:00','Fecha textual válida conservada');
    $zip->open($tmp); $zip->addFromString('xl/styles.xml',str_replace('numFmtId="164"','numFmtId="14"',$styles)); $zip->addFromString('xl/worksheets/sheet1.xml',$xml); $zip->close();
    scCheck(PublicationSpreadsheetParser::parse($tmp,'builtin.xlsx')['rows'][0]['cells'][8]==='2026-08-11 00:00:00','Formato de fecha integrado');
    echo $checks.' comprobaciones Seller Center correctas.'.PHP_EOL;
} finally { unlink($tmp); }
