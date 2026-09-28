# Publicación en tiendas disponibles

La cola incluye Image después de ProductCreate exitoso. Ver
[PUBLICATION_IMAGE.md](PUBLICATION_IMAGE.md) para el contrato, recuperación y
autorización de reemplazo. El endpoint individual conserva ProductCreate como motor interno; no hay modo individual visible.

`api/publication_publish_all.php` acepta un archivo y `confirm=PUBLICAR_TODAS`.
Requiere POST, cabecera `X-Publication-Confirm: 1`, origen permitido y confirmacion explicita. No requiere un flag de entorno.

`PublicationPublisher::prepareQueue` interpreta el archivo una vez y vuelve a
ejecutar Preview y Builder para cada cuenta por separado. Cada tienda aporta su
propia metadata y comprobación de SKU. Solo todas las filas válidas y disponibles
permiten preparar ProductCreate. Si todos los productos existen, PublicationImages
comprueba si corresponde recuperar solo Image. Las tiendas/configuraciones no
verificables quedan bloqueadas. El navegador no puede proporcionar tiendas, XML,
Action ni readiness.

El endpoint masivo conserva su URL, pero ya NO envía ProductCreate: devuelve
`operation=queue_prepared`, tiendas bloqueadas y la lista ordenada `queue` de
tiendas pending. No hay una ruta masiva alternativa que envíe inmediatamente.

`publication-queue.js` controla la cola desde el navegador, en orden CrazyFamily,
OfertasImperdibles, Abizi, omitiendo las bloqueadas. Cada envío usa el endpoint
individual para ProductCreate y publication_image.php para Image. Ambos revalidan
archivo y estado de la tienda. No aceptan XML ni readiness del navegador.
Solo avanza a la siguiente fase o tienda después de FeedStatus
Finished, failed_records=0, errors=[], has_errors=false y
finished_without_errors=true de esa tienda y RequestId. No se verifica todavía
el producto mediante GetProducts después de finalizar el feed.

Ante incertidumbre, error o falta de éxito verificable, la cola se detiene.
Las tiendas posteriores quedan skipped; no hay retry automático de POST.

La UI muestra participantes y bloqueos antes de confirmar. Exige checkbox y
confirmación final en un modal propio, con bloqueo de doble ejecución incluso mientras está abierto.
Prepare repetido no libera ese bloqueo tras un intento; se requiere una nueva
carga. El endpoint individual sigue disponible internamente para la cola.

La cola consulta FeedStatus al recibir RequestId y después cada 5 segundos
mientras Queued/Processing. Límite global: 10 minutos. Cada HTTP tiene un límite
de 90 segundos o el tiempo restante, el menor. Preparar la cola tiene su propio
limite de 10 minutos. Error, Canceled, Finished con fallos/contadores incompletos,
GET fallido, timeout o estado desconocido detienen la cola para revisión manual.
Abortar la espera de un POST no demuestra que Falabella no lo recibió.

Estados visuales: pending, submitting, queued, processing, finished_success,
finished_error, submission_unknown, skipped y blocked. Se conservan resultados
y RequestId por tienda. Actualizar estados tras una parada es solo lectura y NO
reanuda envíos. Los RequestId y resultados de ambas fases se mantienen separados.

## Límites conocidos

No hay idempotencia persistente entre pestañas/sesiones ni persistencia de
recibos. Si se pierde la respuesta completa después de algunos envíos, la UI
marca recepción desconocida y se debe revisar el historial de TODAS las tiendas;
nunca reintentar automáticamente. Tampoco hay transacción entre cuentas ni
garantía frente a cambios externos ocurridos después de revalidar. Cerrar o
recargar pierde la cola en memoria, no cancela feeds recibidos y no la reanuda.

## Diagnóstico de recepción no confirmada

`submission_unknown` conserva ahora `diagnostic_code` y, cuando se recibió un
código HTTP válido, `http_status`. Clasificaciones: `transport_error`,
`http_error`, `falabella_error_response`, `invalid_success_response`,
`missing_request_id`, `unexpected_exception`. Solo ErrorResponse aporta un
mensaje remoto sanitizado; las excepciones arbitrarias se sustituyen por texto
fijo. No se exponen respuestas crudas, URL firmadas ni errores de cURL.
Se mantiene un intento por tienda; ahora cualquier incertidumbre detiene la cola.

La revisión de RIP-2511 confirmó por GET siete existentes en CrazyFamily y siete
disponibles en cada una de las otras cuentas. No se conservó el diagnóstico HTTP
de las solicitudes históricas: no es posible atribuirles ahora una causa exacta.
No se reprodujo un defecto de reutilización del servicio: cada intento crea su
cURL, recalcula firma/timestamp y utiliza XML y credenciales de su propia cuenta.
Timestamps de llamadas dentro del mismo segundo pueden coincidir legítimamente.
La regresión `publication_sequential_service_test.php` reutiliza Publisher y el
servicio de firma real con un transporte falso, incluyendo todos los errores
anteriores mediante llamadas individuales explícitas. Verifica aislamiento del
transporte, no autoriza continuar la cola después de un fallo.

## Verificación

- `publication_queue_test.cjs`: reloj y transporte simulados; espera hasta éxito,
  3/2/1/0 participantes, detención por errores, incertidumbre, timeout y estados
  desconocidos; identidad de feeds y protección contra doble ejecución.

- `publication_all_test.php`: dependencias falsas, sin sockets ni credenciales
  reales; 3/2/1/0 participantes, orden, bloqueos, confirmacion, entradas manipuladas,
  revalidación, respuestas ambiguas, independencia de RequestId/FeedStatus.
- `publication_all_browser.cjs`: todas las APIs interceptadas; Prepare repetido,
  confirmación/cancelación, doble evento, bloqueo compartido y resultados separados.
- `publication_http_boundaries.cjs`: endpoint local, sin archivo; rechazos de
  origen, parámetros, token y archivo antes de cualquier transporte remoto.
- Regresión real de solo lectura FB-RIP-2509: 7 filas, 0 errores, 7 SKU existentes
  en cada cuenta; tres tiendas blocked. Se usó una copia del archivo, sin editar
  el original ni invocar Publisher con dependencias reales.
