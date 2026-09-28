<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
try {
    if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') {
        http_response_code(405); header('Allow: GET'); throw new InvalidArgumentException('Usa GET para consultar FeedStatus.');
    }
    if ($_POST || $_FILES) throw new InvalidArgumentException('Solo se acepta tienda e identificador del feed.');
    require_once dirname(__DIR__,3).'/src/PublicationPublisher.php';
    require_once dirname(__DIR__,3).'/src/FalabellaFeedService.php';
    $configuration=require dirname(__DIR__,3).'/config/publication.php';
    $publisher=new PublicationPublisher(new FalabellaClient(),new FalabellaFeedService(),FALABELLA_ACCOUNTS,$configuration);
    echo json_encode($publisher->feedStatus($_GET),JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
} catch (InvalidArgumentException $e) {
    if (http_response_code()<400) http_response_code(422);
    echo json_encode(['success'=>false,'error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
} catch (RuntimeException $e) {
    http_response_code(502);
    echo json_encode(['success'=>false,'error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success'=>false,'error'=>'No se pudo consultar FeedStatus.']);
}
