# ProductCreate → Image y recuperación

## Contrato confirmado

Fuentes oficiales revisadas antes de implementar:

- https://developers.falabella.com/docs/products/image
- https://developers.falabella.com/docs/products/getproducts
- https://developers.falabella.com/docs/feeds/feedstatus
- https://developers.falabella.com/docs/feeds/feedlist

Image usa POST, Action=Image, Version=1.0, XML como cuerpo. Se firma mediante el
cliente existente. Format=JSON es válido para la respuesta. Por cada SKU:

```xml
<Request>
  <ProductImage>
    <SellerSku>SKU</SellerSku>
    <Images>
      <Image>https://example.invalid/main.jpg</Image>
      <Image>https://example.invalid/second.jpg</Image>
    </Images>
  </ProductImage>
</Request>
```

La primera URL es la principal; máximo ocho por producto. No se envía un nodo
MainImage ni OperatorCode en este contrato. El adaptador ordena MainImage,
Image2…Image8 del Excel, omitiendo vacíos y preservando el orden. Exige una imagen
principal explícita como política local para no elegir otra silenciosamente.
Image **reemplaza las asociaciones previas**, no añade solamente las nuevas.
PNG/JPG, entre 500×500 y 2000×2000 según la documentación. El backend valida URL
HTTP/HTTPS sin credenciales y XML; no descarga recursos externos ni comprueba
contenido, resolución o accesibilidad. La UI muestra esa limitación.

SuccessResponse.Head contiene RequestId y RequestAction=Image. Es recepción,
no éxito final. FeedStatus identifica Action=Image y se exige Finished, cero
FailedRecords y ningún FeedError. RequestId y resultado se guardan por tienda y
fase, sin mezclarlos con ProductCreate. No se encontraron feeds Image recientes
en las tres cuentas durante la investigación; su primer envío real sigue pendiente.

## Implementación y autorización

ImageBuilder es puro y separado de ProductCreateBuilder. PublicationImages
consulta GetProducts en lotes pequeños con paginación limitada y coincidencia
exacta; no usa la BD. Prepare devuelve publication_readiness y
replacement_readiness junto al XML Image diagnóstico. Solo la segunda variante
requiere autorización explícita de reemplazo; el navegador no inventa readiness.

La confirmación inicial prepara una cola mediante publication_publish_all.php.
Por tienda: ProductCreate (si procede), FeedStatus exitoso, Image, FeedStatus
exitoso, siguiente tienda. publication_image.php acepta solo archivo, tienda,
PUBLICAR_IMAGENES, product_feed_id opcional y replace_images opcional. Revalida
cuenta, Excel, metadata, existencia e imágenes antes de enviar. Si llega
product_feed_id comprueba en backend el éxito de ese ProductCreate en la cuenta.
Ni XML, Action, OperatorCode, imágenes arbitrarias ni credenciales se aceptan.

FeedStatus admite un selector de fase limitado a ProductCreate/Image y comprueba
la Action devuelta. La allowlist del transporte solo añade Image 1.0; no cambia
los métodos legacy de Stock/Feeds. No hay ProductUpdate ni ProductRemove.

## Recuperación segura

- Existencia no comprobada o producto eliminado: bloqueado, incluso con autorización.
- MainImage e Images explícitamente vacíos: missing; solo Image elegible.
- Lista ordenada idéntica a las URLs del Excel y principal coincidente: complete;
  cero ProductCreate y cero Image, incluso si se autorizó reemplazo.
- Menos imágenes que las esperadas: incomplete; requiere revisión y reemplazo
  explícito. No se asume que las presentes sean las mismas del Excel.
- Campos ausentes, representación desconocida o URLs diferentes: unverified.
  Solo permite reemplazo tras autorización explícita y producto verificable.
- Error de transporte/API o respuesta paginada incompleta: no_comprobado;
  nunca lo transforma en missing ni permite reemplazo.

Las URLs de CDN pueden cambiar; cantidad suficiente no demuestra equivalencia
ni contenido. El usuario debe revisar la tienda y marcar el checkbox de
reemplazo. La confirmación final reitera el alcance. PHP solo acepta el token
REEMPLAZAR_IMAGENES, no un boolean arbitrario. El permiso no se conserva al cambiar
archivo ni repetir Prepare. Se vuelve a verificar todo antes del envío.

Si Image falla, el producto se conserva, la cola se detiene y las tiendas
posteriores quedan skipped. No hay retry. Una nueva carga puede recuperar solo
Image, sin volver a crear productos. Archivos con mezcla de SKU nuevos y existentes
en una misma tienda permanecen bloqueados: no se crea un subconjunto de filas.

## Polling, UI y límites

Estados por fase: pending/submitting/queued/processing/finished_success/
finished_error/submission_unknown/skipped/blocked. Se mantienen ambos RequestId,
contadores y diagnósticos. Un refresh manual no reanuda la cola.
Se reutilizan 5 segundos entre consultas, 10 minutos globales y 90 segundos
máximos por solicitud. No hay persistencia ni idempotencia entre sesiones; cerrar
la página no cancela un feed. Ante recepción incierta revisar historial antes de
reintentar. Equivalencia de URLs no demuestra igualdad de bytes ni aprobación
comercial de imágenes; Finished sin errores tampoco implica publicación comercial.

## Pruebas

publication_images_test.php: contrato, orden/escape, límites, recuperación,
reemplazo, confirmacion, fase e identificadores usando transporte simulado.
publication_image_queue_test.cjs: ambas fases, esperas, fallos y recuperación.
publication_image_browser.cjs: UI, una confirmación, doble evento, reemplazo,
conteo, RequestId y refresh por fase con todas las APIs interceptadas.
publication_http_boundaries.cjs incluye rechazos del endpoint Image sin archivo.

La regresión de RIP-2514 usa únicamente GET y builders; jamás invoca Image ni
ProductCreate real. La prueba real de Image debe realizarla el usuario después
de revisar esta implementación.
