<?php
declare(strict_types=1);
require_once __DIR__ . '/PublicationSpreadsheetParser.php';

/** In-memory preview. No database or feed dependencies. */
final class PublicationPreview
{
    public const STORES = ['CrazyFamily','OfertasImperdibles','Abizi'];
    public function __construct(private object $client, private array $accounts) {}

    private static function body(array $response): array
    {
        if (isset($response['ErrorResponse']) || !isset($response['SuccessResponse']['Body']) || !is_array($response['SuccessResponse']['Body'])) {
            throw new RuntimeException('Respuesta no verificable de Falabella.');
        }
        return $response['SuccessResponse']['Body'];
    }

    public static function nodes(mixed $node, string $wrapper, string $identity): array
    {
        if ($node===null || $node==='' || $node===[]) return [];
        if (!is_array($node)) throw new RuntimeException('Metadata no interpretable.');
        if (isset($node[$identity]) && is_scalar($node[$identity])) return [$node];
        if (array_key_exists($wrapper,$node)) return self::nodes($node[$wrapper],$wrapper,$identity);
        if (array_is_list($node)) {
            $result=[];
            foreach ($node as $item) array_push($result,...self::nodes($item,$wrapper,$identity));
            return $result;
        }
        throw new RuntimeException('Metadata no interpretable.');
    }

    private static function scalar(mixed $value): string { return is_scalar($value) ? trim((string)$value) : ''; }
    private static function yes(mixed $value): bool { return in_array(strtolower(self::scalar($value)),['1','true','yes'],true); }

    private function tree(array $account): array
    {
        $body=self::body($this->client->getCategoryTree($account));
        $flat=[];
        $walk=function($node, array $path=[]) use (&$walk,&$flat): void {
            foreach (self::nodes($node,'Category','CategoryId') as $category) {
                $id=self::scalar($category['CategoryId']); $name=self::scalar($category['Name']??'');
                $names=array_merge($path,[$name]);
                $children=self::nodes($category['Children']??[],'Category','CategoryId');
                $flat[$id]=['id'=>$id,'name'=>$name,'path'=>implode(' > ',$names),'leaf'=>!$children];
                if ($children) $walk($children,$names);
            }
        };
        $walk($body['Categories']??$body['Category']??[]);
        if (!$flat) throw new RuntimeException('Árbol de categorías vacío.');
        return $flat;
    }

    private static function resolve(string $value, array $tree): ?array
    {
        if (ctype_digit($value)) return $tree[$value]??null;
        if (isset($tree[$value])) return $tree[$value];
        $matches=[];
        foreach ($tree as $category) {
            if (mb_strtolower(trim($category['name']))===mb_strtolower($value) || mb_strtolower($category['path'])===mb_strtolower($value)) $matches[]=$category;
        }
        return count($matches)===1 ? $matches[0] : null;
    }

    private function attributes(array $account, string $category): array
    {
        $body=self::body($this->client->getCategoryAttributes($account,$category));
        $raw=self::nodes($body['Attributes']??$body['Attribute']??[],'Attribute','Name');
        if (!$raw) throw new RuntimeException('No se obtuvieron atributos.');
        $result=[];
        foreach ($raw as $attribute) {
            $clean=[];
            foreach (['Name','Label','FeedName','isMandatory','IsMandatory','AttributeType','InputType','Type','GroupName','IsGlobalAttribute','IsVariation','MaxLength','MinValue','MaxValue','GlobalIdentifier'] as $key) {
                if (isset($attribute[$key]) && is_scalar($attribute[$key])) $clean[$key]=$attribute[$key];
            }
            $clean['options']=[];
            foreach (self::nodes($attribute['Options']??[],'Option','Name') as $option) $clean['options'][]=self::scalar($option['Name']);
            $result[]=$clean;
        }
        return $result;
    }

    public function preview(array $parsed, string $filename): array
    {
        $accounts=[];
        foreach ($this->accounts as $account) if (in_array($account['name']??'',self::STORES,true)) $accounts[$account['name']]=$account;
        $metadataAccount=reset($accounts);
        $tree=[]; $treeError=false;
        try { if (!$metadataAccount) throw new RuntimeException(); $tree=$this->tree($metadataAccount); }
        catch (Throwable $e) { $treeError=true; }
        $cache=[]; $rows=[]; $skuCounts=[];
        foreach ($parsed['rows'] as $source) {
            $base=[]; $cells=[]; $errors=[]; $warnings=[];
            foreach ($parsed['detected_columns'] as $column) {
                $value=$source['cells'][$column['index']]??'';
                $cells[]=$column+['value'=>$value];
                if (str_starts_with($value,'[CELDA NO VALIDABLE:')) $errors[]='Celda con fórmula o error Excel: '.($column['original']?:'columna '.($column['index']+1)).'. Usa valores explícitos.';
                if ($column['base_field']) {
                    $field=$column['base_field'];
                    if (isset($base[$field])) $errors[]="Varias columnas representan {$field}; mapping ambiguo.";
                    else $base[$field]=$value;
                }
            }
            $sku=$base['SellerSku']??''; $categoryInput=$base['PrimaryCategory']??'';
            if ($sku!=='') $skuCounts[$sku]=($skuCounts[$sku]??0)+1;
            $categoryLookup=$categoryInput;
            if (preg_match('/^(\d+)\s*[-–—]\s*/u',$categoryInput,$categoryMatch)) $categoryLookup=$categoryMatch[1];
            $category=self::resolve($categoryLookup,$tree);
            $categoryId=$category['id']??(ctype_digit($categoryLookup)?$categoryLookup:'');
            if ($categoryId!=='') $base['PrimaryCategory']=$categoryId;
            if ($categoryInput==='') $errors[]='PrimaryCategory: categoría vacía o columna ausente.';
            elseif ($treeError) $errors[]='No se pudo verificar la categoría con GetCategoryTree.';
            elseif (!$category) $errors[]='Categoría desconocida o nombre ambiguo; utiliza el CategoryId de Falabella.';
            elseif (!$category['leaf']) $errors[]='La categoría no es de último nivel y no permite crear productos.';
            $attrs=[];
            if ($categoryId!=='') {
                if (!array_key_exists($categoryId,$cache)) {
                    try { $cache[$categoryId]=['attributes'=>$this->attributes($metadataAccount,$categoryId),'error'=>null]; }
                    catch (Throwable $e) { $cache[$categoryId]=['attributes'=>[],'error'=>'No se pudieron obtener atributos con GetCategoryAttributes: categoría rechazada, sin atributos o consulta fallida.']; }
                }
                $attrs=$cache[$categoryId]['attributes'];
                if ($cache[$categoryId]['error']) $errors[]=$cache[$categoryId]['error'];
            }
            $mapped=[]; $variation=[]; $used=[]; $resolutions=[]; $diagnostics=[];
            foreach ($cells as $i=>$cell) {
                $choices=self::mappingCandidates($cell,$attrs,$source['row_number']);
                if (count($choices)>1) $errors[]='Columna ambigua entre atributos de Falabella: '.$cell['original'].'.';
                elseif ($choices) {
                    $attributeIndex=array_key_first($choices);
                    $resolutions[$i]=['attribute'=>$attributeIndex,'source'=>$choices[$attributeIndex]];
                }
            }
            foreach ($attrs as $attributeIndex=>$attribute) {
                $key=self::scalar($attribute['FeedName']??'') ?: self::scalar($attribute['Name']);
                $matches=[];
                foreach ($cells as $i=>$cell) {
                    if (isset($resolutions[$i]) && $resolutions[$i]['attribute']===$attributeIndex) {
                        $cell['mapping_source']=$resolutions[$i]['source'];
                        $cells[$i]['mapping_source']=$resolutions[$i]['source'];
                        $cells[$i]['resolved_feed_name']=$key;
                        $matches[]=$cell;
                        if (isset($used[$i]) && $used[$i]!==$key) $errors[]='Columna ambigua entre atributos de Falabella: '.$cell['original'].'.';
                        $used[$i]=$key;
                    }
                }
                // Empty inherited candidates cannot conflict with a supplied value.
                // Two populated columns remain ambiguous, even when values agree.
                $informed=array_values(array_filter($matches,static fn($m)=>$m['value']!==''));
                if (count($informed)>1) $errors[]="Mapping ambiguo para {$key}: varias columnas coinciden.";
                $value=$informed[0]['value']??'';
                $semanticField=PublicationSpreadsheetParser::baseField($key) ?? PublicationSpreadsheetParser::baseField(self::scalar($attribute['Name']));
                if ($semanticField==='PrimaryCategory' && $categoryId!=='') $value=$categoryId;
                foreach ($matches as $match) $diagnostics[]=['column_original'=>$match['original'],'column_index'=>$match['index'],
                    'feed_name'=>$key,'mapping_source'=>$match['mapping_source'],'value'=>$match['value'],
                    'mandatory'=>self::yes($attribute['isMandatory']??$attribute['IsMandatory']??false),
                    'option_valid'=>$match['value']!=='' && $attribute['options'] ? in_array($match['value'],$attribute['options'],true) : null];
                if ($value!=='' && array_key_exists($key,$mapped)) $errors[]="Metadata ambigua para {$key}.";
                if ($value!=='') $mapped[$key]=$value;
                if (self::yes($attribute['isMandatory']??$attribute['IsMandatory']??false) && $value==='' && !in_array($semanticField,['Status','OperatorCode'],true)) $errors[]="Atributo obligatorio ausente: {$key}.";
                $multi=str_contains(strtolower(self::scalar($attribute['InputType']??'')),'multi');
                if ($value!=='' && $attribute['options'] && !in_array($value,$attribute['options'],true)) {
                    if ($multi) $warnings[]="{$key}: selección múltiple conservada; formato y opciones combinadas pendientes de validación.";
                    else $errors[]="{$key}: opción no permitida por Falabella.";
                }
                if ($value!=='' && !$attribute['options'] && in_array(strtolower(self::scalar($attribute['AttributeType']??'')),['option','multiselect'],true)) $warnings[]="{$key}: opciones no entregadas por la API; validación pendiente.";
                $types=array_map(static fn($k)=>strtolower(self::scalar($attribute[$k]??'')),['Type','InputType','AttributeType']);
                $type=current(array_intersect($types,['integer','int','decimal','float','number','numberfield'])) ?: '';
                if ($value!=='' && in_array($type,['integer','int'],true) && !in_array($semanticField,['PackageLength','PackageWidth','PackageHeight','PackageWeight'],true) && !preg_match('/^-?\d+$/D',$value)) $errors[]="{$key}: debe ser entero.";
                if ($value!=='' && in_array($type,['decimal','float','number','numberfield'],true) && !preg_match('/^-?\d+(\.\d+)?$/D',$value)) $errors[]="{$key}: debe ser numérico, con punto decimal.";
                if ($value!=='' && is_numeric($attribute['MaxLength']??null) && (int)$attribute['MaxLength']>0 && mb_strlen($value)>(int)$attribute['MaxLength']) $errors[]="{$key}: excede MaxLength informado por Falabella.";
                if ($value!=='' && is_numeric($value)) {
                    if (is_numeric($attribute['MinValue']??null) && (float)$value<(float)$attribute['MinValue']) $errors[]="{$key}: menor que MinValue informado por Falabella.";
                    if (is_numeric($attribute['MaxValue']??null) && (float)$value>(float)$attribute['MaxValue']) $errors[]="{$key}: mayor que MaxValue informado por Falabella.";
                }
                if ((($attribute['GroupName']??'')==='Variation' && isset($attribute['IsGlobalAttribute']) && (string)$attribute['IsGlobalAttribute']==='0') || self::yes($attribute['IsVariation']??false)) $variation[$key]=$value;
                // A translated API label can also identify a base field.
                $baseKey=PublicationSpreadsheetParser::baseField($key) ?? PublicationSpreadsheetParser::baseField(self::scalar($attribute['Name']));
                if ($baseKey && !isset($base[$baseKey]) && $value!=='') $base[$baseKey]=$value;
            }
            foreach ($cells as $i=>$cell) if ($cell['value']!=='' && !$cell['base_field'] && !isset($used[$i])) $warnings[]='Columna conservada sin regla confirmada: '.($cell['original']?:'columna '.($i+1)).'.';
            self::validateBase($base,$errors,$warnings);
            if ($variation && empty($base['ParentSku'])) $warnings[]='Atributos de variación detectados sin ParentSku; si pertenece a un grupo debes informar el SKU padre.';
            $warnings[]='Prevalidación: aprobación comercial, marca autorizada, imágenes y reglas no expuestas por la API quedan pendientes.';
            $rows[]=['row_number'=>$source['row_number'],'seller_sku'=>$sku,'category'=>$categoryId?:$categoryInput,'category_input'=>$categoryInput,'category_name'=>$category['name']??'',
                'valid'=>false,'errors'=>$errors,'warnings'=>$warnings,'store_checks'=>[],
                'normalized_data'=>['base'=>$base,'attributes'=>$mapped,'columns'=>$cells], 'attribute_mappings'=>$diagnostics,'variation_attributes'=>$variation];
        }
        $checks=$this->storeChecks($accounts,array_keys($skuCounts));
        $groups=[];
        foreach ($rows as $i=>$row) { $parent=$row['normalized_data']['base']['ParentSku']??''; if ($parent!=='') $groups[$parent][]=$i; }
        foreach ($groups as $parent=>$indexes) {
            $categories=array_unique(array_map(static fn($i)=>$rows[$i]['category'],$indexes));
            $parents=array_keys(array_filter($rows,static fn($r)=>(string)$r['seller_sku']===(string)$parent));
            foreach ($indexes as $i) {
                if (count($categories)>1) $rows[$i]['errors'][]='El grupo ParentSku mezcla categorías.';
                if (!$parents) $rows[$i]['warnings'][]='ParentSku no figura como SellerSku en el archivo; existencia y vínculo del padre pendientes.';
                foreach ($parents as $p) {
                    if (($rows[$p]['normalized_data']['base']['ParentSku']??'')!==(string)$parent) $rows[$i]['errors'][]='El producto padre debe compartir el mismo ParentSku del grupo.';
                    if ($rows[$p]['category']!==$rows[$i]['category']) $rows[$i]['errors'][]='La categoría del padre no coincide con la variante.';
                }
                if (count($indexes)>1 && array_filter($rows[$i]['variation_attributes'],static fn($v)=>$v!=='')) {
                    foreach ($indexes as $j) if ($i!==$j && $rows[$i]['variation_attributes']===$rows[$j]['variation_attributes']) { $rows[$i]['errors'][]='Combinación de atributos de variación duplicada en el grupo.'; break; }
                }
            }
        }
        foreach ($rows as &$row) {
            $sku=$row['seller_sku'];
            if (($skuCounts[$sku]??0)>1) $row['errors'][]='SellerSku duplicado dentro del archivo.';
            foreach (self::STORES as $store) {
                $status=$sku===''?'no_comprobado':($checks[$store][$sku]??'no_comprobado');
                $row['store_checks'][$store]=['status'=>$status];
                if ($status==='existente') $row['warnings'][]="{$store}: SKU existente; futura creación bloqueada en esta tienda. No se actualizará.";
                elseif ($status==='eliminado') $row['warnings'][]="{$store}: historial eliminado detectado. La reutilización del SKU no está confirmada; ProductCreate permanece bloqueado.";
                elseif ($status==='no_comprobado') $row['warnings'][]="{$store}: no se pudo comprobar la existencia del SKU.";
            }
            $row['errors']=array_values(array_unique($row['errors'])); $row['warnings']=array_values(array_unique($row['warnings']));
            $row['valid']=!$row['errors'];
        }
        unset($row);
        $valid=count(array_filter($rows,static fn($r)=>$r['valid']));
        return ['success'=>true,'filename'=>$filename,'detected_sheet'=>$parsed['detected_sheet'],'header_row'=>$parsed['header_row'],
            'total_rows'=>count($rows),'valid_rows'=>$valid,'invalid_rows'=>count($rows)-$valid,
            'detected_categories'=>array_values(array_unique(array_filter(array_column($rows,'category'),static fn($v)=>$v!==''))),
            'metadata_store'=>$metadataAccount['name']??null,'category_metadata'=>$cache,
            'detected_columns'=>$parsed['detected_columns'],'rows'=>$rows];
    }

    private static function validateBase(array $data, array &$errors, array &$warnings): void
    {
        // Source: developers.falabella.com/docs/products/productcreate (2026-09-22).
        foreach (['SellerSku','Name','Description','Brand','Price','Stock','ConditionType','PackageHeight','PackageWidth','PackageLength','PackageWeight'] as $key) {
            if (($data[$key]??'')==='') $errors[]="{$key}: campo obligatorio ausente.";
        }
        foreach (['Price','SpecialPrice','PackageWeight','PackageHeight','PackageWidth','PackageLength','Stock'] as $key) {
            $value=$data[$key]??'';
            if ($value!=='' && !preg_match('/^-?\d+(\.\d+)?$/D',$value)) $errors[]="{$key}: formato numérico inválido (usa punto decimal, sin separadores de miles).";
        }
        foreach (['Stock'] as $key) if (($data[$key]??'')!=='' && !preg_match('/^-?\d+$/D',$data[$key])) $errors[]="{$key}: debe ser entero según la estructura de creación.";
        foreach (['PackageLength','PackageWidth','PackageHeight','PackageWeight'] as $key) {
            $value=$data[$key]??'';
            if ($value!=='' && is_numeric($value) && (!is_finite((float)$value) || (float)$value<=0)) $errors[]="{$key}: debe ser numérico positivo.";
        }
        if (($data['Description']??'')!=='' && (mb_strlen($data['Description'])<6 || mb_strlen($data['Description'])>25000)) $errors[]='Description: debe tener entre 6 y 25000 caracteres.';
        if (($data['Status']??'')!=='' && !in_array($data['Status'],['active','inactive'],true)) $errors[]='Status: debe ser active o inactive.';
        if (($data['Status']??'')==='') $warnings[]='Status será definido por la integración al publicar.';
        if (($data['OperatorCode']??'')==='') $warnings[]='OperatorCode se resolverá desde la configuración de la tienda seleccionada al publicar.';
        if (($data['SpecialPrice']??'')!=='' || ($data['SpecialFromDate']??'')!=='' || ($data['SpecialToDate']??'')!=='') {
            foreach (['SpecialPrice','SpecialFromDate','SpecialToDate'] as $key) if (($data[$key]??'')==='') $errors[]="{$key}: requerido cuando se informa una oferta.";
            foreach (['SpecialFromDate','SpecialToDate'] as $key) if (($data[$key]??'')!=='') {
                $date=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$data[$key]);
                if (!$date || $date->format('Y-m-d H:i:s')!==$data[$key]) $errors[]="{$key}: formato requerido YYYY-MM-DD HH:MM:SS.";
            }
        }
    }

    /** Base semantics cannot be overridden by copied Excel validations. */
    private static function mappingCandidates(array $cell,array $attributes,int $row): array
    {
        if (($cell['base_field']??null)!==null) {
            $matches=[];
            foreach ($attributes as $i=>$attribute) {
                $base=PublicationSpreadsheetParser::baseField(self::scalar($attribute['FeedName']??''))
                    ?? PublicationSpreadsheetParser::baseField(self::scalar($attribute['Name']??''));
                if ($base===$cell['base_field']) $matches[$i]='base_field';
            }
            // Even without API metadata, preserve the base column without attribute fallback.
            return $matches;
        }
        $links=[]; $specific=[]; $columnLinks=[]; $transverse=false;
        foreach ($cell['excel_validations']??[] as $link) {
            $candidate=PublicationSpreadsheetParser::normalize($link['feed_name_candidate']);
            $single=isset($link['first_column'],$link['last_column']) && $link['first_column']===$link['last_column'];
            if ($single) $columnLinks[]=$candidate;
            if ($row<$link['first_row'] || $row>$link['last_row']) continue;
            $links[]=$candidate;
            if ($single) $specific[]=$candidate;
            elseif (isset($link['first_column'],$link['last_column']) && $link['first_column']!==$link['last_column']) $transverse=true;
        }
        if ($transverse) {
            // A copied multi-column rule is weaker than a confirmed header or
            // the column's own unambiguous validation elsewhere in the workbook.
            $header=self::headerCandidates($cell,$attributes);
            if (count($header)===1) return $header;
            if ($specific) $links=$specific;
            elseif (count(array_unique($columnLinks))===1) {
                $candidate=$columnLinks[0]; $confirmed=[];
                foreach ($attributes as $i=>$attribute) if (PublicationSpreadsheetParser::normalize(self::scalar($attribute['FeedName']??''))===$candidate) $confirmed[$i]='excel_validation';
                if ($confirmed) return $confirmed;
            }
        }
        $links=array_values(array_unique($links));
        if ($links) {
            $matches=[];
            foreach ($attributes as $i=>$attribute) if (in_array(PublicationSpreadsheetParser::normalize(self::scalar($attribute['FeedName']??'')),$links,true)) $matches[$i]='excel_validation';
            // Conflicting ranges are ambiguous even if just one target exists in the API.
            if (count($links)>1 && count($matches)<2) return [-1=>'excel_validation',-2=>'excel_validation'];
            return $matches;
        }
        return self::headerCandidates($cell,$attributes);
    }

    private static function headerCandidates(array $cell,array $attributes):array
    {
        foreach (['FeedName'=>'feed_name','Name'=>'name','Label'=>'label'] as $field=>$source) {
            $matches=[];
            foreach ($attributes as $i=>$attribute) if ($cell['normalized']!=='' && $cell['normalized']===PublicationSpreadsheetParser::normalize(self::scalar($attribute[$field]??''))) $matches[$i]=$source;
            if ($matches) return $matches;
        }
        $matches=[];
        foreach ($attributes as $i=>$attribute) foreach (['FeedName'=>'feed_name','Name'=>'name','Label'=>'label'] as $field=>$source) {
            if (!empty($attribute[$field]) && $cell['normalized']!=='' && PublicationSpreadsheetParser::attributeKey($cell['original'])===PublicationSpreadsheetParser::attributeKey((string)$attribute[$field])) {
                $matches[$i]=$cell['base_field']?'base_field':$source;
                break;
            }
        }
        return $matches;
    }

    private function storeChecks(array $accounts, array $skus): array
    {
        $checks=[];
        foreach (self::STORES as $store) {
            $checks[$store]=array_fill_keys($skus,'no_comprobado');
            if (!isset($accounts[$store])) continue;
            $pending=[];
            // Small URL batches, bounded pagination. Never infer absence from an API error.
            foreach (array_chunk($skus,20) as $batch) {
                try {
                    $found=[]; $complete=false;
                    for ($offset=0;$offset<1000;$offset+=100) {
                        $body=self::body($this->client->getPublicationProducts($accounts[$store],$batch,$offset));
                        if (!array_key_exists('Products',$body)) throw new RuntimeException();
                        $products=self::nodes($body['Products'],'Product','SellerSku');
                        foreach ($products as $product) {
                            $sku=self::scalar($product['SellerSku']);
                            if (!in_array($sku,array_map('strval',$batch),true)) throw new RuntimeException('Filtro no respetado.');
                            $found[$sku]=true;
                        }
                        if (count($products)<100) { $complete=true; break; }
                    }
                    if ($complete) foreach ($batch as $sku) {
                        if (isset($found[$sku])) $checks[$store][$sku]='existente';
                        else $pending[]=$sku;
                    }
                } catch (Throwable $e) { /* Preserve unknown; never return transport errors or signed URLs. */ }
            }
            if (!$pending) continue;
            // One bounded scan per store/request. Incomplete history never proves availability.
            try {
                $history=[]; $seen=[]; $complete=false;
                for ($offset=0;$offset<1000;$offset+=100) {
                    $body=self::body($this->client->getPublicationDeletedProducts($accounts[$store],$offset));
                    if (!array_key_exists('Products',$body)) throw new RuntimeException();
                    $products=self::nodes($body['Products'],'Product','SellerSku');
                    if (count($products)>100) throw new RuntimeException('Límite no respetado.');
                    foreach ($products as $product) {
                        $sku=self::scalar($product['SellerSku']);
                        if ($sku==='' || isset($seen[$sku])) throw new RuntimeException('Paginación no verificable.');
                        $seen[$sku]=true;
                        if (!preg_match('/^(.+)_DELETED_(\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2})$/D',$sku,$match)) continue;
                        // Reject nested deletion suffixes and impossible calendar timestamps.
                        if (str_contains($match[1],'_DELETED_')) continue;
                        $date=DateTimeImmutable::createFromFormat('!Y-m-d_H-i-s',$match[2]);
                        if (!$date || $date->format('Y-m-d_H-i-s')!==$match[2]) continue;
                        $history[$match[1]]=true;
                    }
                    if (count($products)<100) { $complete=true; break; }
                }
                if ($complete) foreach ($pending as $sku) $checks[$store][$sku]=isset($history[$sku])?'eliminado':'disponible';
            } catch (Throwable $e) { /* Necessary history failed: pending SKUs remain unknown. */ }
        }
        return $checks;
    }
}
