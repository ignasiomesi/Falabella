# Publicación masiva: fase de previsualización

El endpoint `POST /api/publication_preview.php` recibe multipart con campo `file`.
No importa Database ni FalabellaFeedService. Solo usa GetCategoryTree,
GetCategoryAttributes y GetProducts; no construye XML de productos ni envía feeds.

## Lectura y mapping

PublicationSpreadsheetParser es independiente de SpreadsheetParser, que permanece
intacto para sus consumidores actuales. Lee workbook.xml y sus relaciones, textos
compartidos e inline/rich text. Prefiere `Subir plantilla` entre hojas interpretables;
detecta encabezados por coincidencias de campos base y conserva el número real de
fila. Una selección ambigua entre hojas devuelve error.

Cada columna conserva índice, original, normalizado y campo base. Los sufijos #n y #IM1…#IM8
se quitan únicamente del nombre normalizado; las columnas repetidas y sin nombre
se conservan por posición. Name/Label/FeedName de la API amplían el mapping por
categoría, con errores ante coincidencias ambiguas. Las columnas desconocidas
se conservan y generan advertencia, sin convertirlas en atributos inventados.

CategoryId, prefijo `273 - ruta / de / categoría`, nombre exacto único o ruta `Padre > Hijo` se resuelven contra el árbol
real. Se rechazan categorías intermedias y nombres ambiguos. Los atributos se
consultan una vez por ID durante cada carga, usando la primera cuenta configurada
de las tres tiendas reconocidas; la respuesta y la UI indican esa cuenta.

SKU se consulta en las tres cuentas por GetProducts con Filter=all y SkuSellerList
JSON, en lotes de 20 y con paginación limitada. Disponible exige respuesta válida,
filtro respetado y lectura completa; cualquier fallo queda como no_comprobado.
Existente es una advertencia explícita de bloqueo de futura creación por tienda.

## Reglas y fuentes

Documentación oficial consultada el 2026-09-22:

- https://developers.falabella.com/docs/products/getcategoryattributes
- https://developers.falabella.com/docs/products/getcategorytree
- https://developers.falabella.com/docs/products/productcreate
- https://developers.falabella.com/docs/products/getproducts

Los campos base obligatorios, descripción, estado, tipos de dimensiones y reglas
condicionales de ofertas vienen de ProductCreate. No se llama ese endpoint.
La obligatoriedad, opciones y MaxLength de atributos vienen de la respuesta API.
No se asignan valores por defecto; tampoco se inventa OperatorCode cuando falta.
Status y OperatorCode ausentes en la plantilla generan notas de integración,
no errores del archivo, incluso si la metadata los define obligatorios para la API.
Si Status sí viene informado, se sigue comprobando su valor.

Los nombres Seller Center de precio, cantidad y ofertas se traducen a los campos
base. Código de barras, garantía, paquetes e imágenes también se reconocen.
Las traducciones de vocabulario (por ejemplo CostumeGenre → GeneroDeVestuario)
solo producen un atributo si Name/Label/FeedName de la API confirma el destino.
Las reglas y opciones nunca se obtienen de una lista de categorías fija.

Los estilos de fecha del XLSX y workbookPr.date1904 permiten convertir seriales
a YYYY-MM-DD HH:MM:SS, incluidas fracciones del día. Los números sin estilo de
fecha y las fechas textuales no se convierten. Referencia de los calendarios:
https://support.microsoft.com/en-US/Excel/date-systems-in-excel

## Pruebas

```sh
docker compose exec -T app php tests/publication_test.php
docker compose exec -T app php tests/publication_sellercenter_test.php
node --check modules/publication/frontend/publication.js
```

La suite PHP fabrica CSV/XLSX temporales y usa un cliente simulado: archivos
ilegibles, hoja auxiliar, encabezados desplazados, rich text, ceros iniciales,
columnas duplicadas/adicionales, campos faltantes, SKU duplicado, varias categorías,
atributos/opciones, variantes, errores API, SKU existente en una o tres tiendas,
caché y firma HMAC. No accede a red ni a BD.

`tests/publication_browser.cjs` usa Playwright con Edge. Variable opcional
PLAYWRIGHT_MODULE: ruta a la instalación local de Playwright. Comprueba navegación,
Catálogo local de solo lectura, panel Stock, Historial/Órdenes simulados,
rechazo real de XLSX corrupto, previsualización simulada, escaping HTML y vista móvil.
Bloquea solicitudes de escritura ajenas al endpoint de preview.

Verificación inicial: 45 comprobaciones PHP aprobadas, php -l de todos los PHP
nuevos/modificados, node --check de los JS nuevos/modificados y navegador Edge.
Docker app quedó activo y db saludable. Además se verificaron consultas reales
GetCategoryTree, GetCategoryAttributes (37 atributos en la categoría consultada),
filtro exacto GetProducts en las tres cuentas y previsualización completa de una
fila simulada incompleta contra la API real: rechazada como correspondía.
No se ejecutaron operaciones de stock ni publicaciones para comprobar regresiones.

Regresión con FB-RIP-913.xlsx: hoja Subir plantilla, encabezados fila 4, cinco filas,
categoría 273 y 45 atributos obtenidos de GetCategoryAttributes. Resultado: cero
errores y siete advertencias por fila (35 ocurrencias): Status, OperatorCode,
validación comercial pendiente, ParentSku pendiente de integración y existencia
del SKU en cada una de las tres tiendas. Price=30290, Stock=0, SpecialPrice=27290.
Fechas: 46245 → 2026-08-11 00:00:00 y 46295 → 2026-09-30 00:00:00.

Diagnóstico GetProducts de RIP-913-XS/S/M/L/XL: las tres tiendas devuelven
ParentSku=RIP-913-XS, BusinessUnit.Status=active y OperatorCode=facl para las
cinco tallas. El archivo conserva ParentSku=913. Este único caso no se usa para
inferir una regla general ni para rellenar silenciosamente campos al publicar.
La suite Seller Center agrega 32 comprobaciones sintéticas sin red ni BD.

## Límites explícitos

- Probado con FB-RIP-913.xlsx y fixtures adicionales; no certifica todos los
  formatos que Seller Center pueda exportar.
- XLS no admitido. Fórmulas y errores Excel se marcan como no validables;
  no se confía en valores de fórmula almacenados. No se calculan fórmulas.
- No se reconstruye formato visual de números ni ceros agregados
  por formato de celda. Identificadores con ceros iniciales deben guardarse como texto.
- Máximo 10 MB comprimidos (además del límite de PHP), 64 MB descomprimidos,
  300000 celdas, 1024 columnas y 2000 filas de producto. No se trunca silenciosamente.
- Marca autorizada, validez comercial de EAN, imágenes, reglas regionales,
  dependencias entre atributos y aprobación final quedan pendientes.
- Valores múltiples con separador no confirmado generan advertencia.
- ParentSku ausente sin evidencia de un grupo genera advertencia; grupos explícitos
  se revisan por categoría, padre y combinación de atributos de variación.
- Atributos se verifican con una cuenta, no se certifican permisos por categoría
  para las tres tiendas. SKU sí se verifica separadamente en las tres.
- Consultas secuenciales; cargas grandes dependen de latencia, límites y disponibilidad
  de Falabella. Una fila válida no constituye garantía de publicación.

Sin commit ni push como parte de esta implementación.
