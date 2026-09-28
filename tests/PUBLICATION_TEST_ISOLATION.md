# Aislamiento de pruebas de publicación

La operación normal no utiliza `PUBLICATION_LIVE_ENABLED`. Un valor antiguo en
`.env` se ignora. La autorización sigue siendo la confirmación explícita y la
revalidación del servidor; no existe un modo de prueba visible en la aplicación.

Cada suite PHP carga `publication_test_bootstrap.php`. Define una constante
exclusiva del proceso de pruebas que impide ejecutar el transporte real de
publicación antes de cURL. Los servicios fake y las subclases que reemplazan
`publicationRequest` permiten probar envíos, firma y errores sin abrir sockets.
`publication_transport_isolation_test.php` comprueba el bloqueo de POST y GET.
La constante no se acepta por HTTP ni se obtiene de `.env`.

Las suites de cola Node inyectan transporte y reloj. Las suites de navegador de
publicación interceptan las APIs y proporcionan respuestas locales; las rutas
inesperadas no deben continuar hacia el servidor. Las pruebas de límites HTTP
locales no suben archivos, por lo que se rechazan antes de instanciar transporte.
Las pruebas de Preview con archivo corrupto tampoco alcanzan servicios remotos.

No usar plantillas válidas contra endpoints de envío reales en pruebas. Para
nuevas pruebas, utilizar las mismas dependencias falsas e incluir el bootstrap;
nunca cargar credenciales reales en un fake. No se necesita cambiar `.env` ni
recrear el contenedor para habilitar publicaciones de usuarios.
