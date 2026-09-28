<?php
declare(strict_types=1);
require_once __DIR__.'/PublicationPreview.php';

/** Pure XML preparation: no HTTP client, credentials, filesystem or database. */
final class ProductCreateBuilder
{
    private const ROOT_FIELDS = ['SellerSku','ParentSku','Name','PrimaryCategory','Description','Brand','ProductId'];
    private const BUSINESS_FIELDS = ['Price','SpecialPrice','SpecialFromDate','SpecialToDate','Stock'];
    private const DATA_FIELDS = ['ConditionType','PackageHeight','PackageWidth','PackageLength','PackageWeight','SellerWarranty','PackagePieces'];

    public function __construct(private array $configuration) {}

    public function build(array $preview, array $configuredStores): array
    {
        if (empty($preview['success']) || empty($preview['rows']) || ($preview['invalid_rows']??1)!==0) {
            throw new InvalidArgumentException('La plantilla debe superar la prevalidación antes de preparar XML.');
        }
        $status=$this->configuration['status']??'';
        if (!in_array($status,['active','inactive'],true)) throw new InvalidArgumentException('PUBLICATION_STATUS no está configurado con un estado válido.');
        $rows=$preview['rows']; $groups=[];
        foreach ($rows as $i=>$row) {
            if (empty($row['valid']) || !empty($row['errors'])) throw new InvalidArgumentException('Hay filas inválidas; no se preparó XML parcial.');
            $logical=$row['normalized_data']['base']['ParentSku']??'';
            if ($logical!=='') $groups[$logical][]=$i;
        }
        $parents=[];
        foreach ($groups as $indexes) {
            // Only explicit groups with multiple rows are transformed. File order
            // chooses a real SKU deterministically, without guessing sizes or colours.
            if (count($indexes)<2) continue;
            $first=$rows[$indexes[0]];
            $attributes=$preview['category_metadata'][$first['category']]['attributes']??[];
            $supportsVariations=false;
            foreach ($attributes as $attribute) {
                if (($attribute['GroupName']??'')==='Variation' && (string)($attribute['IsGlobalAttribute']??'')==='0') $supportsVariations=true;
            }
            if (!$supportsVariations) throw new InvalidArgumentException('El grupo explícito no tiene atributos de variación confirmados por la metadata.');
            foreach ($indexes as $i) {
                if ($rows[$i]['category']!==$first['category']) throw new InvalidArgumentException('El grupo de variantes mezcla categorías.');
                $parents[$i]=$first['seller_sku'];
            }
        }
        $products=[];
        foreach ($rows as $i=>$row) {
            $base=$row['normalized_data']['base'];
            $metadata=$preview['category_metadata'][$row['category']]??null;
            if (!$metadata || !empty($metadata['error']) || empty($metadata['attributes'])) throw new InvalidArgumentException('Falta metadata válida de la categoría para construir XML.');
            $root=[]; $data=[]; $variation=[]; $images=[];
            $original=$base['ParentSku']??'';
            $parent=$parents[$i]??'';
            if ($original!=='' && !isset($parents[$i]) && $original!==$row['seller_sku']) {
                throw new InvalidArgumentException('Fila '.$row['row_number'].': ParentSku pertenece a un grupo incompleto; incluye todas sus variantes para preparar XML.');
            }
            foreach (self::ROOT_FIELDS as $key) {
                $value=$key==='ParentSku'?$parent:($base[$key]??'');
                if ($value!=='') $root[$key]=$value;
            }
            foreach (self::DATA_FIELDS as $key) if (($base[$key]??'')!=='') $data[$key]=$base[$key];
            foreach (['MainImage','Image2','Image3','Image4','Image5','Image6','Image7','Image8'] as $key) {
                if (($base[$key]??'')!=='') $images[$key]=$base[$key];
            }
            $mapped=$row['normalized_data']['attributes']; $recognized=[];
            foreach ($metadata['attributes'] as $attribute) {
                $key=(string)($attribute['FeedName']??'') ?: (string)($attribute['Name']??'');
                if (!array_key_exists($key,$mapped) || $mapped[$key]==='') continue;
                if (in_array($key,['Request','Product','ProductData','BusinessUnits','BusinessUnit','Images','Image'],true)) throw new InvalidArgumentException('La metadata contiene un nombre estructural reservado: '.$key);
                $recognized[$key]=true;
                $canonical=PublicationSpreadsheetParser::baseField($key) ?? PublicationSpreadsheetParser::baseField((string)($attribute['Name']??''));
                if (in_array($canonical,array_merge(self::ROOT_FIELDS,self::BUSINESS_FIELDS,['Status','OperatorCode']),true)) continue;
                if (isset($images[$canonical??''])) continue;
                $isVariation=($attribute['GroupName']??'')==='Variation' && (string)($attribute['IsGlobalAttribute']??'')==='0';
                if ($isVariation) {
                    $variation[$key]=$mapped[$key];
                    $root[$key]=$mapped[$key];
                    unset($data[$key]);
                } elseif (($attribute['AttributeType']??'')==='system') {
                    $root[$key]=$mapped[$key];
                    unset($data[$key]);
                } else {
                    $data[$key]=$mapped[$key];
                }
            }
            foreach ($mapped as $key=>$value) if ($value!=='' && !isset($recognized[$key])) throw new InvalidArgumentException('Atributo sin metadata verificable: '.$key);
            foreach ($row['warnings'] as $warning) if (str_starts_with($warning,'Columna conservada sin regla confirmada:')) {
                throw new InvalidArgumentException('Fila '.$row['row_number'].': no se puede preparar sin resolver una columna informada. '.$warning);
            }
            $business=[];
            foreach (self::BUSINESS_FIELDS as $key) if (($base[$key]??'')!=='') $business[$key]=$base[$key];
            foreach (['SellerSku','Name','PrimaryCategory','Description','Brand'] as $key) if (($root[$key]??'')==='') throw new InvalidArgumentException('Campo requerido no disponible: '.$key);
            foreach (['Price','Stock'] as $key) if (($business[$key]??'')==='') throw new InvalidArgumentException('Campo requerido no disponible: '.$key);
            $warnings=array_values(array_filter($row['warnings'],static fn($w)=>
                !str_starts_with($w,'Status será definido') && !str_starts_with($w,'OperatorCode se resolverá') &&
                !str_starts_with($w,'ParentSku no figura como SellerSku')));
            $warnings[]='Status='.$status.' agregado por la integración (configuración backend), no tomado del Excel.';
            $warnings[]='OperatorCode proviene de la configuración backend de cada tienda.';
            if ($parent!=='') $warnings[]='Grupo lógico '.$original.': ParentSku preparado como '.$parent.' (primer SellerSku del grupo en el archivo).';
            elseif ($original!=='') $warnings[]='Fila sin otras variantes: se omite ParentSku en el XML.';
            if ($images) $warnings[]='Imágenes conservadas separadamente; no se incluyen ni se envían en este XML.';
            $products[]=['SellerSku'=>$row['seller_sku'],'ParentSku_original'=>$original,'ParentSku'=>$parent,
                'variation_attributes'=>$variation,'ProductData'=>$data,'product_fields'=>$root,
                'business_values'=>$business,'business_units'=>[],'images'=>$images,'warnings'=>$warnings];
        }
        $readiness=[]; $xmlByStore=[];
        foreach (PublicationPreview::STORES as $store) {
            $operator=$this->configuration['operators'][$store]??'';
            $reasons=[]; $existing=[]; $deleted=[]; $unknown=[];
            if (!in_array($store,$configuredStores,true)) $reasons[]='Tienda no configurada en FALABELLA_ACCOUNTS.';
            if (!is_string($operator) || !preg_match('/^[a-z][a-z0-9_-]*$/D',$operator)) $reasons[]='OperatorCode ausente o inválido en la configuración backend.';
            foreach ($rows as $row) {
                $check=$row['store_checks'][$store]['status']??'no_comprobado';
                if ($check==='existente') $existing[]=$row['seller_sku'];
                elseif ($check==='eliminado') $deleted[]=$row['seller_sku'];
                elseif ($check!=='disponible') $unknown[]=$row['seller_sku'];
            }
            $canBuild=!$reasons;
            if ($existing) $reasons[]='Hay SellerSku existentes; ProductCreate está bloqueado y no se convertirá a ProductUpdate.';
            if ($deleted) $reasons[]='El SellerSku posee historial eliminado en Falabella. La reutilización del SKU no está confirmada; ProductCreate permanece bloqueado.';
            if ($unknown) $reasons[]='No se ha podido comprobar la existencia de todos los SKU.';
            if ($canBuild) {
                foreach ($products as &$product) $product['business_units'][$store]=['OperatorCode'=>$operator]+$product['business_values']+['Status'=>$status];
                unset($product);
                $xmlByStore[$store]=$this->xml($products,$store);
            }
            $readiness[$store]=['status'=>$reasons?'blocked':'ready','creation_blocked'=>(bool)$reasons,
                'reasons'=>$reasons,'existing_sku_count'=>count($existing),'existing_skus'=>$existing,
                'deleted_sku_count'=>count($deleted),'deleted_skus'=>$deleted,
                'unchecked_sku_count'=>count($unknown),'operator_code'=>$canBuild?$operator:null,'xml_prepared'=>$canBuild];
        }
        foreach ($products as &$product) unset($product['business_values']);
        unset($product);
        $unique=array_unique(array_values($xmlByStore));
        return ['success'=>true,'api_version'=>'1.0','diagnostic_only'=>true,'products_count'=>count($products),
            'categories'=>$preview['detected_categories'],'status_source'=>'backend_configuration','integration_status'=>$status,
            'xml'=>count($unique)===1?reset($unique):null,'xml_by_store'=>$xmlByStore,
            'products'=>$products,'store_readiness'=>$readiness,
            'warnings'=>['Vista previa técnica. No se enviará ningún producto a Falabella.',
                'ready solo indica ausencia de bloqueos comprobados; no garantiza aprobación comercial.'],
        ];
    }

    private function xml(array $products,string $store): string
    {
        $doc=new DOMDocument('1.0','UTF-8'); $doc->formatOutput=true;
        $request=$doc->appendChild($doc->createElement('Request'));
        foreach ($products as $product) {
            $node=$request->appendChild($doc->createElement('Product'));
            foreach ($product['product_fields'] as $key=>$value) $this->append($doc,$node,$key,$value);
            $units=$node->appendChild($doc->createElement('BusinessUnits'));
            $unit=$units->appendChild($doc->createElement('BusinessUnit'));
            foreach ($product['business_units'][$store] as $key=>$value) $this->append($doc,$unit,$key,$value);
            if ($product['ProductData']) {
                $data=$node->appendChild($doc->createElement('ProductData'));
                foreach ($product['ProductData'] as $key=>$value) $this->append($doc,$data,$key,$value);
            }
        }
        $xml=$doc->saveXML();
        $check=new DOMDocument();
        if (!$check->loadXML($xml,LIBXML_NONET)) throw new InvalidArgumentException('No se pudo construir XML válido.');
        return $xml;
    }

    private function append(DOMDocument $doc,DOMNode $parent,string $name,string $value): void
    {
        if ($value==='') return;
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*$/D',$name)) throw new InvalidArgumentException('FeedName no válido como elemento XML: '.$name);
        if (!preg_match('/^[\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]*$/uD',$value)) throw new InvalidArgumentException('Valor con caracteres no permitidos en XML 1.0: '.$name);
        $element=$parent->appendChild($doc->createElement($name));
        $element->appendChild($doc->createTextNode($value));
    }
}
