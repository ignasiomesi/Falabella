<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
try {
    if (($_SERVER['REQUEST_METHOD']??'GET')!=='POST') {
        http_response_code(405); header('Allow: POST');
        throw new InvalidArgumentException('Usa POST con la plantilla para preparar la vista previa XML.');
    }
    if ($_GET || $_POST || array_diff(array_keys($_FILES),['file'])) throw new InvalidArgumentException('Solo se acepta el archivo; la configuración de publicación se resuelve en el backend.');
    if (isset($_SERVER['HTTP_ORIGIN'])) {
        $origin=parse_url($_SERVER['HTTP_ORIGIN']);
        $host=($origin['host']??'').(isset($origin['port'])?':'.$origin['port']:'');
        if ($host!==($_SERVER['HTTP_HOST']??'')) { http_response_code(403); throw new InvalidArgumentException('Origen de carga no permitido.'); }
    }
    require_once dirname(__DIR__,3).'/src/ProductCreateBuilder.php';
    require_once dirname(__DIR__,3).'/src/PublicationImages.php';
    $file=$_FILES['file']??null;
    if (!is_array($file) || !is_string($file['name']??null) || !is_string($file['tmp_name']??null)) throw new InvalidArgumentException('Selecciona una plantilla XLSX o CSV.');
    if (($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) throw new InvalidArgumentException('Archivo subido inválido o superior al límite del servidor.');
    $filename=basename(str_replace('\\','/',$file['name']));
    $parsed=PublicationSpreadsheetParser::parse($file['tmp_name'],$filename);
    require_once dirname(__DIR__,3).'/config/config.php';
    require_once dirname(__DIR__,3).'/src/FalabellaClient.php';
    // Revalidate on the server: never trust preview JSON or status sent by a browser.
    $preview=(new PublicationPreview(new FalabellaClient(),FALABELLA_ACCOUNTS))->preview($parsed,$filename);
    if ($preview['invalid_rows']>0) {
        http_response_code(422);
        echo json_encode(['success'=>false,'error'=>'La plantilla tiene errores. Valídala y corrígelos antes de preparar XML.','preview'=>$preview],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
    } else {
        $configuration=require dirname(__DIR__,3).'/config/publication.php';
        $result=(new ProductCreateBuilder($configuration))->build($preview,array_column(FALABELLA_ACCOUNTS,'name'));
        $inspector=new PublicationImages(new FalabellaClient());
        $result['publication_readiness']=$inspector->readiness($result,$preview,FALABELLA_ACCOUNTS);
        $result['replacement_readiness']=$inspector->readiness($result,$preview,FALABELLA_ACCOUNTS,true);
        try { $result['image_preview']=(new ImageBuilder())->build($result['products']); }
        catch (InvalidArgumentException $e) { $result['image_preview']=['error'=>$e->getMessage()]; }
        echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
    }
} catch (InvalidArgumentException $e) {
    if (http_response_code()<400) http_response_code(422);
    echo json_encode(['success'=>false,'error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success'=>false,'error'=>'No se pudo preparar el XML. Revisa la configuración y disponibilidad del servidor.']);
}
