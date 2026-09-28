<?php
declare(strict_types=1);
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

try {
    if (($_SERVER['REQUEST_METHOD']??'GET')!=='POST') {
        http_response_code(405); header('Allow: POST');
        throw new InvalidArgumentException('Usa POST con una plantilla XLSX o CSV.');
    }
    // Browser cross-origin uploads are not part of this local application flow.
    if (isset($_SERVER['HTTP_ORIGIN'])) {
        $origin=parse_url($_SERVER['HTTP_ORIGIN']);
        $host=($origin['host']??'').(isset($origin['port'])?':'.$origin['port']:'');
        if ($host!==($_SERVER['HTTP_HOST']??'')) {
            http_response_code(403); throw new InvalidArgumentException('Origen de carga no permitido.');
        }
    }
    require_once dirname(__DIR__,3).'/src/PublicationPreview.php';
    $file=$_FILES['file']??null;
    if (!is_array($file) || !is_string($file['name']??null) || !is_string($file['tmp_name']??null)) throw new InvalidArgumentException('Selecciona un archivo XLSX o CSV (revisa el límite de carga del servidor).');
    if (($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK) throw new InvalidArgumentException('La carga falló o supera el límite de tamaño del servidor.');
    if (!is_uploaded_file($file['tmp_name'])) throw new InvalidArgumentException('Archivo subido inválido.');
    $filename=basename(str_replace('\\','/',$file['name']));
    $parsed=PublicationSpreadsheetParser::parse($file['tmp_name'],$filename);
    require_once dirname(__DIR__,3).'/config/config.php';
    require_once dirname(__DIR__,3).'/src/FalabellaClient.php';
    $result=(new PublicationPreview(new FalabellaClient(),FALABELLA_ACCOUNTS))->preview($parsed,$filename);
    echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException $e) {
    if (http_response_code()<400) http_response_code(422);
    echo json_encode(['success'=>false,'error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success'=>false,'error'=>'No se pudo completar la previsualización. Revisa la configuración y disponibilidad del servidor.']);
}
