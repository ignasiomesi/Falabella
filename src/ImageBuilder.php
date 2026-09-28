<?php
declare(strict_types=1);

/** Official Image v1.0: Request/ProductImage/SellerSku + Images/Image. No I/O. */
final class ImageBuilder
{
    public const FIELDS=['MainImage','Image2','Image3','Image4','Image5','Image6','Image7','Image8'];

    public function build(array $products): array
    {
        $doc=new DOMDocument('1.0','UTF-8'); $doc->formatOutput=true;
        $root=$doc->appendChild($doc->createElement('Request')); $rows=[]; $total=0;
        foreach ($products as $product) {
            $sku=$product['SellerSku']??''; $images=$product['images']??[];
            if (!is_string($sku) || $sku==='' || isset($rows[$sku]) || !is_array($images) || array_diff(array_keys($images),self::FIELDS)) throw new InvalidArgumentException('SKU o columnas de imágenes no verificables.');
            $urls=[];
            foreach (self::FIELDS as $field) {
                $url=$images[$field]??'';
                if ($url==='') continue;
                if (!is_string($url) || !filter_var($url,FILTER_VALIDATE_URL)) throw new InvalidArgumentException('Imagen: URL no válida.');
                $parts=parse_url($url);
                if (!in_array(strtolower($parts['scheme']??''),['http','https'],true) || isset($parts['user']) || isset($parts['pass'])) throw new InvalidArgumentException('Imagen: solo URL HTTP/HTTPS sin credenciales.');
                $urls[]=$url;
            }
            if (!$urls || empty($images['MainImage'])) throw new InvalidArgumentException('Falta Imagen principal; no se prepara un feed Image vacío.');
            if (count($urls)>8) throw new InvalidArgumentException('Máximo ocho imágenes por SKU.');
            $node=$root->appendChild($doc->createElement('ProductImage'));
            $this->text($doc,$node,'SellerSku',$sku);
            $list=$node->appendChild($doc->createElement('Images'));
            foreach ($urls as $url) $this->text($doc,$list,'Image',$url);
            $rows[$sku]=$urls; $total+=count($urls);
        }
        if (!$rows) throw new InvalidArgumentException('No hay productos con imágenes para enviar.');
        return ['xml'=>$doc->saveXML(),'images_by_sku'=>$rows,'products_count'=>count($rows),'images_count'=>$total];
    }

    private function text(DOMDocument $doc,DOMNode $node,string $name,string $text):void
    {
        if (!preg_match('/^[\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]*$/uD',$text)) throw new InvalidArgumentException('Caracteres XML inválidos en imágenes.');
        $node->appendChild($doc->createElement($name))->appendChild($doc->createTextNode($text));
    }
}
