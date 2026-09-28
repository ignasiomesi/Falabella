<?php
declare(strict_types=1);

/** Publication-only adapter. Never falls back from XLSX to CSV. */
final class PublicationSpreadsheetParser
{
    public const MAX_ROWS = 2000;
    public const MAX_BYTES = 10485760;

    public static function normalize(string $value): string
    {
        $value = preg_replace('/\s*#(?:\d+|IM[1-8])\s*$/iu', '', trim($value));
        $value = strtr(mb_strtolower($value, 'UTF-8'), ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u','ñ'=>'n']);
        return preg_replace('/[^\p{L}\p{N}]/u', '', $value);
    }

    public static function baseField(string $header): ?string
    {
        $aliases = [
            'SellerSku'=>['SKU del vendedor','SKU vendedor'], 'ParentSku'=>['SKU padre','SKU del padre'],
            'PrimaryCategory'=>['Categoría primaria','Categoría principal'], 'Name'=>['Nombre','Nombre del producto'],
            'Description'=>['Descripción','Descripción del producto'], 'Brand'=>['Marca'],
            'Price'=>['Precio','PriceFalabella'], 'Stock'=>['Cantidad','Quantity','QuantityFalabella'], 'Status'=>['Estado'],
            'PackageHeight'=>['Alto del paquete','Altura del paquete'], 'PackageWidth'=>['Ancho del paquete'],
            'PackageLength'=>['Largo del paquete'], 'PackageWeight'=>['Peso del paquete'],
            'ConditionType'=>['Condición','Condición del producto'], 'ProductId'=>['EAN','EAN/UPC/ISBN','Código de barras'],
            'OperatorCode'=>['Código del operador'], 'SpecialPrice'=>['Precio de oferta','SalePriceFalabella'],
            'SpecialFromDate'=>['Fecha inicio oferta','SaleStartDateFalabella'], 'SpecialToDate'=>['Fecha fin oferta','SaleEndDateFalabella'],
            'SellerWarranty'=>['Garantía del vendedor'], 'PackagePieces'=>[],
            'MainImage'=>['Imagen principal'], 'Image2'=>['Imagen2'], 'Image3'=>['Imagen3'],
            'Image4'=>['Imagen4'], 'Image5'=>['Imagen5'], 'Image6'=>['Imagen6'], 'Image7'=>['Imagen7'], 'Image8'=>['Imagen8'],
        ];
        $key = self::normalize($header);
        foreach ($aliases as $field => $names) {
            foreach (array_merge([$field], $names) as $name) {
                if ($key === self::normalize($name)) return $field;
            }
        }
        return null;
    }

    /** Vocabulary translations only: an attribute must still exist in the live API. */
    public static function attributeKey(string $header): string
    {
        $key=self::normalize($header);
        $translations=[
            'basiccolor'=>'ColorBasico', 'size'=>'Talla', 'costumegenre'=>'GeneroDeVestuario',
            'sleeveslength'=>'LargoDeMangas', 'jacketvesttype'=>'TipoDeChaquetaChaleco',
            'composition'=>'Composicion', 'design'=>'Diseno', 'modelmeasures'=>'MedidasDelModelo',
            'clasptype'=>'TipoDeCierre', 'collartype'=>'TipoDeCuello',
            'paisdeproduccion'=>'ProductionCountry', 'contenidodelpaquete'=>'PackageContent',
            'garantiadelproducto'=>'ProductWarranty', 'detallesdelacondiciondelproducto'=>'ConditionTypeNote',
        ];
        return self::normalize(self::baseField($header) ?? $translations[$key] ?? $header);
    }

    public static function parse(string $path, string $filename): array
    {
        if (!is_readable($path) || filesize($path) === 0) throw new InvalidArgumentException('Archivo vacío o ilegible.');
        if (filesize($path) > self::MAX_BYTES) throw new InvalidArgumentException('El archivo supera 10 MB.');
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (!in_array($ext, ['xlsx','csv'], true)) throw new InvalidArgumentException('Solo se aceptan XLSX y CSV; XLS no está soportado.');
        $validations=[];
        $sheets = $ext === 'xlsx' ? self::xlsx($path,$validations) : ['CSV' => self::csv($path)];
        $candidates = [];
        foreach ($sheets as $name => $matrix) {
            foreach ($matrix as $number => $cells) {
                $fields = array_values(array_unique(array_filter(array_map([self::class, 'baseField'], $cells))));
                $score = count($fields);
                if ($score >= 2 && (in_array('SellerSku', $fields, true) || in_array('PrimaryCategory', $fields, true))) {
                    $candidates[] = ['sheet'=>$name,'row'=>$number,'score'=>$score,'preferred'=>self::normalize($name)==='subirplantilla'];
                }
            }
        }
        usort($candidates, static fn($a,$b) => ($b['preferred'] <=> $a['preferred']) ?: ($b['score'] <=> $a['score']) ?: ($a['row'] <=> $b['row']));
        if (!$candidates) throw new InvalidArgumentException('No se pudo detectar la hoja y los encabezados de carga de Falabella.');
        $chosen = $candidates[0];
        if (isset($candidates[1]) && $chosen['preferred'] === $candidates[1]['preferred'] && $chosen['score'] === $candidates[1]['score'] && $chosen['sheet'] !== $candidates[1]['sheet']) {
            throw new InvalidArgumentException('Hay varias hojas de carga posibles. Usa una hoja llamada Subir plantilla.');
        }
        $matrix = $sheets[$chosen['sheet']];
        $headers = $matrix[$chosen['row']];
        $max = max(array_keys($headers));
        foreach ($matrix as $number=>$cells) if ($number > $chosen['row'] && $cells) $max = max($max, max(array_keys($cells)));
        $columns = [];
        for ($i=0; $i<=$max; $i++) {
            $original = $headers[$i] ?? '';
            $links=[];
            foreach ($validations[$chosen['sheet']]??[] as $rule) {
                if ($i<$rule['first_column'] || $i>$rule['last_column']) continue;
                foreach ($sheets as $sheetName=>$optionRows) {
                    if (self::normalize($sheetName)!=='opciones' || mb_strtolower($sheetName)!==mb_strtolower($rule['sheet'])) continue;
                    $candidate=$optionRows[1][$rule['option_column']]??'';
                    if ($candidate!=='' && !str_starts_with($candidate,'[CELDA NO VALIDABLE:')) $links[]=$rule+['feed_name_candidate'=>$candidate];
                }
            }
            $columns[] = ['index'=>$i,'original'=>$original,'normalized'=>self::normalize($original),'base_field'=>self::baseField($original),'excel_validations'=>$links];
        }
        $rows = [];
        foreach ($matrix as $number=>$cells) {
            if ($number <= $chosen['row'] || !array_filter($cells, static fn($v)=>trim($v)!=='')) continue;
            $rows[] = ['row_number'=>$number,'cells'=>$cells];
        }
        if (!$rows) throw new InvalidArgumentException('No se detectaron filas de productos.');
        if (count($rows)>self::MAX_ROWS) throw new InvalidArgumentException('Máximo 2000 filas por previsualización.');
        return ['detected_sheet'=>$chosen['sheet'],'header_row'=>$chosen['row'],'detected_columns'=>$columns,'rows'=>$rows];
    }

    private static function xml(string|false $data): SimpleXMLElement
    {
        if ($data === false || preg_match('/<!DOCTYPE|<!ENTITY/i', $data)) throw new InvalidArgumentException('XLSX ilegible: XML ausente o no permitido.');
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($data, SimpleXMLElement::class, LIBXML_NONET);
            if ($xml === false) throw new InvalidArgumentException('XLSX corrupto: XML inválido.');
            return $xml;
        } finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
    }

    private static function xlsx(string $path, array &$validations): array
    {
        if (!class_exists('ZipArchive') || !function_exists('simplexml_load_string')) throw new InvalidArgumentException('El servidor requiere ZIP y SimpleXML para leer XLSX.');
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) throw new InvalidArgumentException('XLSX corrupto o ilegible: no es un libro ZIP válido.');
        try {
            $size=0;
            for ($i=0;$i<$zip->numFiles;$i++) { $size += $zip->statIndex($i)['size']; }
            if ($size>64*1024*1024 || $zip->numFiles>5000) throw new InvalidArgumentException('XLSX demasiado grande al descomprimir (máximo 64 MB).');
            $book = self::xml($zip->getFromName('xl/workbook.xml'));
            $properties=$book->xpath('/*/*[local-name()="workbookPr"]');
            $date1904=in_array(strtolower((string)($properties[0]['date1904']??'')),['1','true'],true);
            $dateStyles=[];
            if (($raw=$zip->getFromName('xl/styles.xml'))!==false) {
                $styles=self::xml($raw); $formats=[];
                foreach ($styles->xpath('/*/*[local-name()="numFmts"]/*') as $format) $formats[(int)$format['numFmtId']]=(string)$format['formatCode'];
                foreach ($styles->xpath('/*/*[local-name()="cellXfs"]/*') as $i=>$style) {
                    $id=(int)$style['numFmtId'];
                    // Ignore quoted literals, escapes, colours and conditions; elapsed times are not calendar dates.
                    $code=preg_replace('/"[^"]*"|\\\\.|\[[^\]]*\]/u','',$formats[$id]??'');
                    $dateStyles[$i]=in_array($id,array_merge(range(14,17),[22],range(27,36),range(50,58)),true)
                        || (bool)preg_match('/[yd]/i',$code);
                }
            }
            $rels = self::xml($zip->getFromName('xl/_rels/workbook.xml.rels'));
            $targets=[];
            foreach ($rels->xpath('//*[local-name()="Relationship"]') as $rel) {
                if ((string)$rel['TargetMode']==='External') continue;
                $target = (string)$rel['Target'];
                if (str_contains($target, '..')) continue;
                $targets[(string)$rel['Id']] = str_starts_with($target,'/') ? ltrim($target,'/') : 'xl/'.$target;
            }
            $strings=[];
            if (($raw=$zip->getFromName('xl/sharedStrings.xml'))!==false) {
                foreach (self::xml($raw)->xpath('//*[local-name()="si"]') as $si) $strings[] = self::text($si);
            }
            $sheets=[]; $cellCount=0;
            foreach ($book->xpath('//*[local-name()="sheet"]') as $sheet) {
                $attrs=$sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                $id=(string)$attrs['id'];
                if (!isset($targets[$id])) throw new InvalidArgumentException('XLSX ilegible: relación de hoja ausente.');
                $xml=self::xml($zip->getFromName($targets[$id])); $matrix=[];
                $validations[(string)$sheet['name']]=self::listValidations($xml);
                foreach ($xml->xpath('//*[local-name()="sheetData"]/*[local-name()="row"]') as $row) {
                    $number=(int)$row['r']; $cells=[];
                    if ($number<1) throw new InvalidArgumentException('XLSX ilegible: fila sin número.');
                    foreach ($row->xpath('./*[local-name()="c"]') as $cell) {
                        if (++$cellCount>300000) throw new InvalidArgumentException('La plantilla supera 300000 celdas.');
                        if (!preg_match('/^([A-Z]+)[0-9]+$/', (string)$cell['r'], $m)) throw new InvalidArgumentException('XLSX ilegible: referencia de celda inválida.');
                        $col=0; foreach (str_split($m[1]) as $letter) $col=$col*26+ord($letter)-64;
                        if ($col>1024) throw new InvalidArgumentException('Máximo 1024 columnas por plantilla.');
                        $values=$cell->xpath('./*[local-name()="v"]'); $value=(string)($values[0]??'');
                        $type=(string)$cell['t'];
                        if ($type==='s') {
                            if (!ctype_digit($value) || !array_key_exists((int)$value,$strings)) throw new InvalidArgumentException('XLSX corrupto: texto compartido inválido.');
                            $value=$strings[(int)$value];
                        } elseif ($type==='inlineStr') $value=self::text($cell);
                        elseif (($type==='' || $type==='n') && ($dateStyles[(int)$cell['s']]??false) && is_numeric($value)) {
                            $value=self::excelDate($value,$date1904);
                        }
                        if ($cell->xpath('./*[local-name()="f"]') || $type==='e') $value='[CELDA NO VALIDABLE: fórmula o error Excel]';
                        $cells[$col-1]=trim($value);
                    }
                    if ($cells) $matrix[$number]=$cells;
                }
                $sheets[(string)$sheet['name']]=$matrix;
            }
            return $sheets;
        } finally { $zip->close(); }
    }

    private static function text(SimpleXMLElement $node): string
    {
        return implode('', array_map(static fn($n)=>(string)$n, $node->xpath('.//*[local-name()="t"]')));
    }

    /** Standard OOXML and x14 list validations. Parse references, never evaluate formulas. */
    private static function listValidations(SimpleXMLElement $xml): array
    {
        $result=[];
        foreach ($xml->xpath('//*[local-name()="dataValidation"]') as $validation) {
            if ((string)$validation['type']!=='list') continue;
            $formulaNode=$validation->xpath('./*[local-name()="formula1"]');
            if (!$formulaNode) continue;
            $nested=$formulaNode[0]->xpath('./*[local-name()="f"]');
            $formula=trim((string)($nested[0]??$formulaNode[0]));
            // Only local single-column ranges, quoted or unquoted sheet names.
            if (!preg_match("/^=?('(?:[^']|'')+'|[^'!\\[\\]]+)!\\$?([A-Z]+)\\$?([1-9][0-9]*):\\$?([A-Z]+)\\$?([1-9][0-9]*)$/iD",$formula,$m)) continue;
            $sheet=trim($m[1]);
            if (str_starts_with($sheet,"'")) $sheet=str_replace("''","'",substr($sheet,1,-1));
            if (self::normalize($sheet)!=='opciones' || strtoupper($m[2])!==strtoupper($m[4]) || (int)$m[3]>(int)$m[5]) continue;
            $rangeNodes=$validation->xpath('./*[local-name()="sqref"]');
            $sqref=(string)($validation['sqref']??'');
            if ($sqref==='') $sqref=(string)($rangeNodes[0]??'');
            foreach (preg_split('/\s+/',trim($sqref)) as $range) {
                if (!preg_match('/^\$?([A-Z]+)\$?([1-9][0-9]*)(?::\$?([A-Z]+)\$?([1-9][0-9]*))?$/iD',$range,$r)) continue;
                $first=self::columnIndex($r[1]); $last=self::columnIndex($r[3]??$r[1]);
                $start=(int)$r[2]; $end=(int)($r[4]??$r[2]);
                if ($first>$last || $start>$end) continue;
                $result[]=['first_column'=>$first,'last_column'=>$last,'first_row'=>$start,'last_row'=>$end,
                    'sheet'=>$sheet,'option_column'=>self::columnIndex($m[2]),'options_range'=>$formula,'applies_to'=>$range];
            }
        }
        return $result;
    }

    private static function columnIndex(string $letters): int
    {
        $column=0;
        foreach (str_split(strtoupper($letters)) as $letter) $column=$column*26+ord($letter)-64;
        return $column-1;
    }

    public static function excelDate(string $value, bool $date1904 = false): string
    {
        $serial=(float)$value;
        if (!is_finite($serial) || $serial<0 || $serial>2957000 || (!$date1904 && (int)floor($serial)===60)) {
            return '[CELDA NO VALIDABLE: fecha Excel fuera de rango]';
        }
        // Excel's 1900 calendar includes a fictitious leap day at serial 60.
        $days=(int)floor($serial);
        if (!$date1904 && $days>60) $days--;
        $seconds=(int)round(($serial-floor($serial))*86400);
        $epoch=new DateTimeImmutable($date1904?'1904-01-01':'1899-12-31',new DateTimeZone('UTC'));
        return $epoch->modify('+'.$days.' days')->modify('+'.$seconds.' seconds')->format('Y-m-d H:i:s');
    }

    private static function csv(string $path): array
    {
        $raw=file_get_contents($path);
        if (str_contains($raw,"\0") || str_starts_with($raw,'PK')) throw new InvalidArgumentException('CSV ilegible o archivo binario.');
        if (!mb_check_encoding($raw,'UTF-8')) $raw=mb_convert_encoding($raw,'UTF-8','Windows-1252');
        $raw=preg_replace('/^\xEF\xBB\xBF/', '', $raw);
        $best=[]; $bestScore=-1;
        foreach ([',',';',"\t",'|'] as $delimiter) {
            $stream=fopen('php://temp','w+'); fwrite($stream,$raw); rewind($stream); $matrix=[]; $score=0; $n=0;
            while (($cells=fgetcsv($stream,0,$delimiter,'"',''))!==false) {
                $matrix[++$n]=array_map(static fn($v)=>trim((string)$v),$cells);
                $score=max($score,count(array_filter(array_map([self::class,'baseField'],$matrix[$n]))));
                if ($n>10000 || count($cells)>1024) { fclose($stream); throw new InvalidArgumentException('CSV excede los límites de filas o columnas.'); }
            }
            fclose($stream);
            if ($score>$bestScore) { $best=$matrix; $bestScore=$score; }
        }
        return $best;
    }
}
