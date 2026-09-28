<?php
declare(strict_types=1);
require_once __DIR__.'/ProductCreateBuilder.php';
require_once __DIR__.'/PublicationSubmissionException.php';
require_once __DIR__.'/PublicationImages.php';

/** Publication orchestration; no persistence. All remote dependencies injectable for offline tests. */
final class PublicationPublisher
{
    public function __construct(private object $client, private object $feeds, private array $accounts, private array $config) {}

    public static function validatePublishInput(array $input): void
    {
        if (array_diff(array_keys($input),['store','confirm']) || !is_string($input['store']??null)
            || !in_array($input['store'],PublicationPreview::STORES,true)) {
            throw new InvalidArgumentException('Selecciona exactamente una tienda permitida. Solo se aceptan tienda y confirmación.');
        }
        if (($input['confirm']??null)!=='PUBLICAR') throw new InvalidArgumentException('Confirma explícitamente la publicación real.');
    }

    private function account(string $store): array
    {
        if (!in_array($store,PublicationPreview::STORES,true)) throw new InvalidArgumentException('Tienda no permitida.');
        $matches=array_values(array_filter($this->accounts,static fn($a)=>($a['name']??'')===$store));
        if (count($matches)!==1 || empty($matches[0]['user_id']) || empty($matches[0]['api_key'])) {
            throw new InvalidArgumentException('La tienda no está configurada de forma verificable.');
        }
        return $matches[0];
    }

    public static function validFeedId(mixed $id): bool
    {
        return is_string($id) && strlen($id)<=64 && (bool)preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4,12}){2,4}$/iD',$id);
    }

    public function publish(string $path,string $filename,array $input): array
    {
        self::validatePublishInput($input);
        $account=$this->account($input['store']);
        $parsed=PublicationSpreadsheetParser::parse($path,$filename);
        $preview=(new PublicationPreview($this->client,$this->accounts))->preview($parsed,$filename);
        if (!$preview['rows'] || $preview['invalid_rows']!==0) throw new InvalidArgumentException('La plantilla no superó la revalidación. No se envió ningún producto.');
        foreach ($preview['rows'] as $row) {
            if (!$row['valid'] || $row['errors'] || ($row['store_checks'][$input['store']]['status']??null)!=='disponible') {
                throw new InvalidArgumentException('Publicación bloqueada: todas las filas deben ser válidas y disponibles en la tienda seleccionada. No se envió ningún producto.');
            }
        }
        $prepared=(new ProductCreateBuilder($this->config))->build($preview,array_column($this->accounts,'name'));
        if (($prepared['store_readiness'][$input['store']]['status']??null)!=='ready') throw new InvalidArgumentException('La tienda no está lista para ProductCreate.');
        return $this->submitPrepared($account,$prepared,$input['store']);
    }

    public static function validatePublishAllInput(array $input): void
    {
        if (array_diff(array_keys($input),['confirm','replace_images']) || ($input['confirm']??null)!=='PUBLICAR_TODAS' || (isset($input['replace_images']) && $input['replace_images']!=='REEMPLAZAR_IMAGENES')) {
            throw new InvalidArgumentException('Solo se acepta la confirmación PUBLICAR_TODAS; las tiendas se determinan en backend.');
        }
    }

    /** Revalidate an ordered queue only. No ProductCreate is sent by this method. */
    public function prepareQueue(string $path,string $filename,array $input): array
    {
        self::validatePublishAllInput($input);
        $parsed=PublicationSpreadsheetParser::parse($path,$filename);
        $stores=[]; $queue=[];
        // Each account supplies its own metadata and existence checks. Never infer
        // readiness from another account, and never accept frontend store lists.
        foreach (PublicationPreview::STORES as $store) {
            try {
                $account=$this->account($store);
                $preview=(new PublicationPreview($this->client,[$account]))->preview($parsed,$filename);
                $reasons=[]; $states=[];
                foreach ($preview['rows'] as $row) {
                    if (!$row['valid'] || $row['errors']) $reasons[]='La plantilla no supera la validación de esta tienda.';
                    $state=$row['store_checks'][$store]['status']??'no_comprobado';
                    if ($state!=='disponible') $states[]=$state;
                }
                foreach (array_unique(array_filter($states,fn($s)=>$s!=='existente')) as $state) $reasons[]=match($state) {
                    'existente'=>'SKU existente: ProductCreate bloqueado.',
                    'eliminado'=>'Historial eliminado: reutilización no confirmada.',
                    default=>'Existencia no comprobada: ProductCreate bloqueado.',
                };
                if ($reasons) {
                    $stores[$store]=['status'=>'blocked','reasons'=>array_values(array_unique($reasons)),'blocked_checks'=>array_values(array_unique($states))];
                    continue;
                }
                $prepared=(new ProductCreateBuilder($this->config))->build($preview,[$store]);
                $readiness=(new PublicationImages($this->client))->readiness($prepared,$preview,[$account],isset($input['replace_images']))[$store];
                if ($readiness['status']!=='ready') {
                    $stores[$store]=$readiness+['blocked_checks'=>array_values(array_unique($states))];
                    $stores[$store]['queue_verification_failed']=['store'=>$store,
                        'product_state'=>$readiness['phases']['ProductCreate']??'unknown',
                        'image_state'=>$readiness['phases']['Image']??'unknown',
                        'expected_state'=>'ready','failed_invariant'=>'publication_readiness'];
                    continue;
                }
                $stores[$store]=array_replace($readiness,['status'=>'pending']);
                $queue[]=$store;
            } catch (Throwable $e) {
                $stores[$store]=['status'=>'blocked','reasons'=>['No se pudo verificar la configuración o validar la plantilla para esta tienda.'],
                    'queue_verification_failed'=>['store'=>$store,'product_state'=>'unknown','image_state'=>'unknown',
                        'expected_state'=>'ready','failed_invariant'=>'account_or_revalidation']];
            }
        }
        $ordered=[];
        foreach (PublicationPreview::STORES as $store) $ordered[$store]=$stores[$store];
        return ['success'=>true,'operation'=>'queue_prepared','products_count'=>count($parsed['rows']),'stores'=>$ordered,
            'queue'=>$queue,'attempted_stores'=>0,'message'=>'Cola preparada. No se ha enviado ProductCreate.'];
    }

    public static function validateImageInput(array $input): void
    {
        if (array_diff(array_keys($input),['store','confirm','product_feed_id','replace_images']) || !is_string($input['store']??null) || !in_array($input['store'],PublicationPreview::STORES,true)
            || ($input['confirm']??null)!=='PUBLICAR_IMAGENES' || (isset($input['replace_images']) && $input['replace_images']!=='REEMPLAZAR_IMAGENES')
            || (isset($input['product_feed_id']) && !self::validFeedId($input['product_feed_id']))) throw new InvalidArgumentException('Solicitud de imágenes no permitida.');
    }

    public function publishImages(string $path,string $filename,array $input):array
    {
        self::validateImageInput($input);
        $store=$input['store']; $account=$this->account($store);
        if (isset($input['product_feed_id'])) {
            $status=$this->feedStatus(['store'=>$store,'feed_id'=>$input['product_feed_id']]);
            if (!$status['finished_without_errors']) throw new InvalidArgumentException('ProductCreate debe terminar sin errores antes de Image.');
        }
        $parsed=PublicationSpreadsheetParser::parse($path,$filename);
        $preview=(new PublicationPreview($this->client,[$account]))->preview($parsed,$filename);
        if (!$preview['rows'] || $preview['invalid_rows']!==0) throw new InvalidArgumentException('La plantilla no supera la revalidación de imágenes.');
        foreach ($preview['rows'] as $row) if (!$row['valid'] || $row['errors'] || ($row['store_checks'][$store]['status']??'')!=='existente') throw new InvalidArgumentException('Image requiere todos los SKU existentes y verificables en esta tienda.');
        $prepared=(new ProductCreateBuilder($this->config))->build($preview,[$store]);
        $readiness=(new PublicationImages($this->client))->readiness($prepared,$preview,[$account],isset($input['replace_images']))[$store];
        if ($readiness['status']==='complete') return ['success'=>true,'status'=>'skipped','store'=>$store,'request_action'=>'Image','message'=>'Imágenes equivalentes ya presentes; no se envió Image.'];
        if ($readiness['status']!=='ready') throw new InvalidArgumentException('Image bloqueado: '.implode(' ',$readiness['reasons']));
        $selected=array_values(array_filter($prepared['products'],fn($p)=>in_array($p['SellerSku'],$readiness['image_skus'],true)));
        $images=(new ImageBuilder())->build($selected);
        return $this->submitPrepared($account,['xml_by_store'=>[$store=>$images['xml']],'products_count'=>$images['products_count']],$store,'Image')+['images_count'=>$images['images_count']];
    }

    private function submitPrepared(array $account,array $prepared,string $store,string $action='ProductCreate'): array
    {
        try {
            $response=$this->feeds->submitFeed($account,$action,$prepared['xml_by_store'][$store],'1.0');
        } catch (Throwable $e) {
            throw new PublicationSubmissionException('unexpected_exception','Resultado de envío no verificable. No reintentes automáticamente; revisa los feeds en Seller Center.');
        }
        $http=is_int($response['http_code']??null) && $response['http_code']>=100 && $response['http_code']<=599 ? $response['http_code'] : null;
        if (!empty($response['transport_error'])) throw new PublicationSubmissionException('transport_error','Error de transporte; recepción no verificable.',$http);
        if ($http===null || $http<200 || $http>=300) throw new PublicationSubmissionException('http_error','Respuesta HTTP sin recepción confirmada.',$http);
        $data=$response['data']??null;
        if (is_array($data) && array_key_exists('ErrorResponse',$data)) {
            $errorHead=is_array($data['ErrorResponse']) && is_array($data['ErrorResponse']['Head']??null) ? $data['ErrorResponse']['Head'] : [];
            throw new PublicationSubmissionException('falabella_error_response','Falabella: '.$this->clean($errorHead['ErrorMessage']??'Solicitud rechazada.'),$http);
        }
        if (!is_array($data) || !is_array($data['SuccessResponse']??null) || !is_array($data['SuccessResponse']['Head']??null)) {
            throw new PublicationSubmissionException('invalid_success_response','Respuesta de Falabella sin estructura SuccessResponse verificable.',$http);
        }
        $payload=$data['SuccessResponse'];
        $head=$payload['Head']??[];
        $id=$head['RequestId']??null;
        if ($id===null || $id==='') throw new PublicationSubmissionException('missing_request_id','Respuesta sin RequestId. Revisa Seller Center antes de volver a enviar.',$http);
        if (!self::validFeedId($id) || ($head['RequestAction']??null)!==$action) throw new PublicationSubmissionException('invalid_success_response','Respuesta sin RequestId/RequestAction verificable. Revisa Seller Center antes de volver a enviar.',$http);
        return ['success'=>true,'request_id'=>$id,'request_action'=>$action,'store'=>$store,
            'products_count'=>$prepared['products_count'],'timestamp'=>$this->clean($head['Timestamp']??''),
            'status'=>'recibido_pendiente','message'=>'Feed recibido por Falabella. Procesamiento pendiente.'];
    }

    public function feedStatus(array $input): array
    {
        if (array_diff(array_keys($input),['store','feed_id','phase']) || !is_string($input['store']??null) || !self::validFeedId($input['feed_id']??null) || !in_array($input['phase']??'ProductCreate',['ProductCreate','Image'],true)) {
            throw new InvalidArgumentException('Indica una tienda y un identificador de feed válido.');
        }
        $account=$this->account($input['store']);
        $phase=$input['phase']??'ProductCreate';
        try { $response=$this->feeds->getPublicationFeedStatus($account,$input['feed_id']); }
        catch (Throwable $e) { throw new RuntimeException('No se pudo consultar FeedStatus.'); }
        $payload=$this->payload($response,false);
        $feed=$payload['Body']['FeedDetail']??null;
        if (!is_array($feed) || ($feed['Feed']??null)!==$input['feed_id'] || ($feed['Action']??null)!==$phase) {
            throw new RuntimeException('FeedStatus no corresponde a la fase solicitada.');
        }
        $status=in_array($feed['Status']??null,['Queued','Processing','Finished','Canceled','Error'],true)?$feed['Status']:'estado_desconocido';
        $errors=[];
        $rawErrors=$feed['FeedErrors']??null;
        $this->collectErrors($rawErrors,$errors);
        if ($rawErrors!==null && $rawErrors!=='' && $rawErrors!==[] && !$errors) $errors[]='Falabella reportó errores sin detalle interpretable.';
        $failed=self::count($feed['FailedRecords']??null);
        $total=self::count($feed['TotalRecords']??null);
        $processed=self::count($feed['ProcessedRecords']??null);
        $hasErrors=($failed!==null && $failed>0) || (bool)$errors || $status==='Error';
        $finished=$status==='Finished' && $failed===0 && !$errors;
        $message=match ($status) {
            'Queued'=>'Feed en cola.', 'Processing'=>'Feed en procesamiento.',
            'Canceled'=>'Feed cancelado.', 'Error'=>'Falabella reportó un error en el feed.',
            'Finished'=>$hasErrors?'Feed terminado con errores.':($finished?'Feed terminado sin errores reportados.':'Feed terminado; resultado no verificable: faltan contadores.'),
            default=>'Estado desconocido; no se puede confirmar el resultado.',
        };
        return ['success'=>true,'store'=>$input['store'],'feed_id'=>$input['feed_id'],'status'=>$status,
            'action'=>$phase,'source'=>$this->clean($feed['Source']??''),'total_records'=>$total,
            'processed_records'=>$processed,'failed_records'=>$failed,'errors'=>array_values(array_unique($errors)),
            'has_errors'=>$hasErrors,'finished_without_errors'=>$finished,'message'=>$message];
    }

    private static function count(mixed $value): ?int
    {
        if (!is_int($value) && !is_string($value)) return null;
        return preg_match('/^\d{1,9}$/D',(string)$value)?(int)$value:null;
    }

    private function payload(array $response,bool $submission): array
    {
        $data=$response['data']??null;
        if (!empty($response['transport_error']) || ($response['http_code']??0)<200 || ($response['http_code']??0)>=300 || !is_array($data)) {
            throw new RuntimeException($submission?'Resultado de envío no verificable. Revisa Seller Center antes de volver a enviar.':'Respuesta FeedStatus no verificable.');
        }
        if (array_key_exists('ErrorResponse',$data)) {
            $message=$this->clean($data['ErrorResponse']['Head']['ErrorMessage']??'Solicitud rechazada.');
            throw new RuntimeException('Falabella: '.$message);
        }
        if (!is_array($data['SuccessResponse']??null)) throw new RuntimeException('Respuesta de Falabella no verificable.');
        return $data['SuccessResponse'];
    }

    private function clean(mixed $value): string
    {
        if (!is_scalar($value)) return '';
        $text=html_entity_decode((string)$value,ENT_QUOTES|ENT_HTML5,'UTF-8');
        foreach ($this->accounts as $account) foreach (['user_id','api_key'] as $key) {
            $secret=$account[$key]??'';
            if ($secret!=='') $text=str_replace([$secret,rawurlencode($secret),urlencode($secret)],'[oculto]',$text);
        }
        $text=preg_replace('~https?://[^\s<>"\']+~i','[URL omitida]',$text);
        $text=preg_replace('/\b(Signature|UserID|api[_ -]?key)\b["\x27]?\s*[=:]\s*["\x27]?[^\s,;<>"\x27]+/i','$1=[oculto]',$text);
        $text=preg_replace('/\b[a-f0-9]{40,}\b/i','[oculto]',$text);
        return mb_substr(strip_tags($text),0,1000);
    }

    private function collectErrors(mixed $node,array &$errors,int $depth=0): void
    {
        if ($depth>12 || count($errors)>=200) return;
        if (is_string($node) && trim($node)!=='') { $errors[]=$this->clean($node); return; }
        if (!is_array($node)) return;
        foreach ($node as $key=>$value) {
            if (is_int($key) || in_array($key,['Error','Errors','FeedError','FeedErrors'],true)) $this->collectErrors($value,$errors,$depth+1);
            elseif (in_array($key,['Message','ErrorMessage','Code','ErrorCode','SellerSku'],true) && is_scalar($value)) $errors[]=$key.': '.$this->clean($value);
        }
    }
}
