# Publicacion Masiva

El usuario valida y prepara el Excel, revisa las tiendas disponibles y confirma
la publicacion con el checkbox y el dialogo final. No necesita editar variables
de entorno ni usar terminal. El modal propio resume las tiendas, productos, imagenes y orden de ejecucion.
El formulario individual ya no se muestra: publish.php se conserva como endpoint
interno de la cola. Detalles tecnicos conserva XML, OperatorCode y diagnosticos.
Preview y Prepare nunca envían productos. El POST a `api/publication_publish.php`
acepta solo `file`, `store`, `confirm=PUBLICAR` y requiere el header
`X-Publication-Confirm: 1`. Rechaza campos adicionales y solicitudes de otro origen.
Repite parser, metadata/validación, existencia actual e historial eliminado y builder.
Todas las filas deben estar disponibles en la tienda elegida; no publica parcialmente.

El servicio reutiliza la firma HMAC y envía ProductCreate versión 1.0 con XML.
No registra datos en BD. No reintenta el POST ni sigue redirects: ante timeout,
respuesta perdida o RequestId ausente, revisar Seller Center antes de repetir.
La UI bloquea un segundo envío desde el mismo archivo seleccionado tras un intento.
No hay garantía de idempotencia entre navegadores o sesiones concurrentes.

Guardar el RequestId mostrado: no se persiste localmente. Se puede consultar de nuevo
con tienda y RequestId en el formulario FeedStatus.
FeedStatus usa GET, versión 1.0 y FeedID. Finished solo se informa sin errores reportados
si FailedRecords es explícitamente cero y FeedErrors está vacío. No equivale a
verificación del producto mediante GetProducts; esa verificación posterior es manual.
Los errores estructurados se muestran sanitizados; no se descargan archivos de errores.

No se envían imágenes: permanecen separadas en Prepare. No hay restauración,
conversión a ProductUpdate ni publicación en múltiples tiendas.

Referencias oficiales revisadas:
- https://developers.falabella.com/docs/products/productcreate
- https://developers.falabella.com/docs/feeds/feedstatus

Las pruebas de publicación usan fakes, nunca credenciales reales para enviar.
