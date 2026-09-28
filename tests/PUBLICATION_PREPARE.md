# Fase 2: preparación local del XML

`POST /api/publication_prepare.php` recibe únicamente el archivo multipart `file`.
Repite SpreadsheetParser de publicación y PublicationPreview en el servidor con
GetCategoryTree, GetCategoryAttributes y GetProducts. No acepta preview JSON, XML,
credenciales, firmas ni configuración del navegador. No hay cliente HTTP ni acceso
a BD dentro de ProductCreateBuilder, ni código de envío en prepare.php.

La preparación es atómica: una fila inválida impide el XML completo. Columnas
informadas sin mapping confirmado o grupos incompletos tampoco se omiten en silencio.

## Configuración

`config/publication.php` define exclusivamente configuración de esta fase:

- `PUBLICATION_STATUS`: active por defecto, admite active/inactive.
- `PUBLICATION_CRAZYFAMILY_OPERATOR_CODE`: facl por defecto.
- `PUBLICATION_OFERTASIMPERDIBLES_OPERATOR_CODE`: facl por defecto.
- `PUBLICATION_ABIZI_OPERATOR_CODE`: facl por defecto.

Los operadores son una configuración explícita de estas tiendas chilenas, basada
en sus respuestas GetProducts observadas. Un override vacío/inválido o una cuenta
ausente bloquea esa tienda y no produce su XML. No se modificaron las credenciales
ni la configuración de los otros módulos. Status del Excel, si existe, no determina
el XML de esta fase: la política central de integración prevalece y se informa.

## Estructura

El cuerpo es un documento XML UTF-8 con raíz Request y un Product por fila.
Los campos base y atributos `AttributeType=system` van bajo Product; los campos
comerciales se traducen a BusinessUnits/BusinessUnit. Los atributos con
GroupName=Variation e IsGlobalAttribute=0 van bajo Product. El resto de atributos
confirmados se ubica en ProductData. No hay listas de talla/color/material en el
constructor. Los nombres de nodos usan FeedName y, si falta, Name.

Cada texto se escribe con DOMDocument::createTextNode; esto escapa XML y conserva
el HTML de Description como texto. Nombres de elemento inválidos y caracteres
prohibidos en XML 1.0 se rechazan. No se generan nodos vacíos innecesarios; stock
cero se conserva. Las imágenes se devuelven en products[].images, nunca en XML.

La versión API 1.0 corresponde al parámetro de una futura solicitud, no a un
atributo inventado en Request. Se devuelve como api_version. No se construye URL
firmada de ProductCreate ni se realiza esa solicitud.

## ParentSku

Filas con un mismo ParentSku lógico no vacío y categoría coherente forman un grupo
explícito. Si contiene varias filas y metadata de variación, se usa el primer
SellerSku en el orden del archivo como ParentSku para todas, incluido el padre.
ParentSku_original conserva el valor Excel. No se ordenan tallas ni se interpreta
el texto del SKU. Filas independientes no reciben padre; una autorreferencia aislada
se omite. Un padre externo en un grupo de una sola fila requiere completar el grupo
y bloquea preparación. No se pretende replicar vínculos con productos existentes.

Esta elección determinista es política de integración: la documentación exige
escoger un SKU real del grupo, pero no prescribe cuál. Coincide con FB-RIP-913.

## Respuesta y bloqueos

Devuelve products_count, categories, products, store_readiness y xml_by_store.
El campo xml contiene el cuerpo común cuando todos los XML generados coinciden;
si los operadores difieren queda null y debe inspeccionarse xml_by_store.
BusinessUnits se devuelven por tienda en products[].business_units.

Un SKU existente o no comprobado implica blocked/creation_blocked=true, sin
impedir el XML diagnóstico cuando la configuración es válida. ready significa
sin esos bloqueos comprobables, no aprobación comercial. No existe botón de envío.

## Verificación

```sh
docker compose exec -T app php tests/product_create_builder_test.php
docker compose exec -T app php tests/publication_test.php
docker compose exec -T app php tests/publication_sellercenter_test.php
node --check modules/publication/frontend/publication.js
```

`tests/publication_prepare_browser.cjs` usa Playwright y Edge; PLAYWRIGHT_MODULE
permite señalar su instalación. Prueba habilitación tras validación, cambio de
archivo, XML mostrado como texto, configuración visible y bloqueos. También llama
al endpoint real con métodos/parámetros prohibidos, rechazados antes de consultar
Falabella. `tests/publication_browser.cjs` cubre navegación existente.

Resultado real FB-RIP-913.xlsx mediante HTTP local:

- 5 productos, categoría 273, ParentSku 913 → RIP-913-XS.
- Variación: ColorBasico, Color, Talla directamente bajo Product.
- ProductData: ConditionType, PackageHeight, PackageWidth, PackageLength,
  PackageWeight, SellerWarranty, PackagePieces, FitPrendaSuperior, Composicion,
  Diseno, GeneroDeVestuario, LargoDeMangas, MaterialDeVestuario, MedidasDelModelo,
  TipoDeChaquetaChaleco, TipoDeCierre y TipoDeCuello.
- BusinessUnit: OperatorCode facl, Price 30290, SpecialPrice 27290,
  SpecialFromDate 2026-08-11 00:00:00, SpecialToDate 2026-09-30 00:00:00,
  Stock 0 y Status active (agregado por integración).
- Tres imágenes separadas por producto; ninguna imagen incluida en XML.
- CrazyFamily, OfertasImperdibles y Abizi: blocked, 5 SKU existentes por tienda.

33 comprobaciones del constructor y las 77 de fase 1 aprobadas. DOMDocument valida
que el XML está bien formado y las pruebas XPath revisan su estructura. No se ha
validado contra un XSD oficial ni mediante envío; aprobación del producto, permisos
de categoría de cada tienda y otras reglas no expuestas siguen pendientes.

Referencia oficial: https://developers.falabella.com/docs/products/productcreate
No se envió ProductCreate, Image ni ningún feed. Sin escrituras de productos/stock,
sin cambios en módulos Stock/Órdenes/Feeds, sin commit ni push.
