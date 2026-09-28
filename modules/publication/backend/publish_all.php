<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
try {
    if (($_SERVER['REQUEST_METHOD']??'GET')!=='POST') {
        http_response_code(405); header('Allow: POST'); throw new InvalidArgumentException('Usa POST para confirmar la publicación en tiendas disponibles.');
    }
    if (($_SERVER['HTTP_X_PUBLICATION_CONFIRM']??'')!=='1' || ($_SERVER['HTTP_SEC_FETCH_SITE']??'')==='cross-site') {
        http_response_code(403); throw new InvalidArgumentException('Confirmación de origen requerida.');
    }
    if (isset($_SERVER['HTTP_ORIGIN'])) {
        $origin=parse_url($_SERVER['HTTP_ORIGIN']);
        $host=($origin['host']??'').(isset($origin['port'])?':'.$origin['port']:'');
        if ($host!==($_SERVER['HTTP_HOST']??'')) { http_response_code(403); throw new InvalidArgumentException('Origen no permitido.'); }
    }
    require_once dirname(__DIR__,3).'/src/PublicationPublisher.php';
    if ($_GET || array_diff(array_keys($_FILES),['file'])) throw new InvalidArgumentException('Parámetros no permitidos.');
    PublicationPublisher::validatePublishAllInput($_POST);
    require_once dirname(__DIR__,3).'/config/config.php';
    $configuration=require dirname(__DIR__,3).'/config/publication.php';
    $file=$_FILES['file']??null;
    if (!is_array($file) || !is_string($file['name']??null) || !is_string($file['tmp_name']??null)
        || ($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException('Selecciona una plantilla subida válida.');
    }
    require_once dirname(__DIR__,3).'/src/FalabellaFeedService.php';
    $publisher=new PublicationPublisher(new FalabellaClient(),new FalabellaFeedService(),FALABELLA_ACCOUNTS,$configuration);
    // Kept at the previous URL so stale clients cannot trigger the old immediate loop.
    // This endpoint prepares a queue; only publish.php submits one store per request.
    $result=$publisher->prepareQueue($file['tmp_name'],basename(str_replace('\\','/',$file['name'])),$_POST);
    http_response_code(200);
    echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
} catch (InvalidArgumentException $e) {
    if (http_response_code()<400) http_response_code(422);
    echo json_encode(['success'=>false,'error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success'=>false,'error'=>'Resultado no verificable. Revisa el historial de las tres tiendas antes de volver a enviar.']);
}
