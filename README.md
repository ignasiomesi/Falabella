# Falabella Unified Multi-Store Catalog

Dashboard web para sincronizar y visualizar el catálogo de productos de 3 cuentas de Falabella Seller Center en una sola interfaz.

## Estructura del Proyecto

```
falabella/
├── .env                    ← Variables de entorno (credenciales)
├── .gitignore
├── config/
│   └── config.php          ← Cargador de .env y constantes
├── db/
│   └── schema.sql          ← Script SQL de creación de tablas
├── src/
│   ├── Database.php        ← Singleton PDO
│   └── FalabellaClient.php ← Cliente API con HMAC-SHA256 y paginación
├── api/
│   ├── sync.php            ← POST: sincronizar las 3 tiendas
│   ├── clean.php           ← POST: limpiar inventarios
│   └── get_catalog.php     ← GET:  catálogo unificado en JSON
└── public/
    ├── index.html          ← Dashboard principal
    ├── css/styles.css
    └── js/app.js
```

## Requisitos

- PHP 8.1+
- MySQL 5.7+ / MariaDB 10.3+ (o PostgreSQL con adaptaciones)
- Extensiones PHP: `pdo_mysql`, `curl`, `json`

## Instalación

### 1. Clonar y configurar

```bash
cd /var/www/html
git clone <repo> falabella
cd falabella
cp .env.example .env
# Editar .env con las credenciales reales
```

### 2. Crear la base de datos

```sql
CREATE DATABASE falabella_catalog CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

```bash
mysql -u root -p falabella_catalog < db/schema.sql
```

### 3. Configurar el servidor web

**Apache** — Agregar en `httpd.conf` o `.htaccess`:
```apache
<Directory "/var/www/html/falabella">
    AllowOverride All
</Directory>
```

**Nginx** — Ejemplo de bloque server:
```nginx
server {
    listen 80;
    server_name catalog.tudominio.cl;
    root /var/www/html/falabella/public;
    index index.html;

    location /api/ {
        root /var/www/html/falabella;
        fastcgi_pass unix:/run/php/php8.1-fpm.sock;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    }
}
```

### 4. Verificar

```bash
# Probar la sincronización
curl -X POST http://localhost/falabella/api/sync.php

# Obtener el catálogo
curl http://localhost/falabella/api/get_catalog.php

# Limpiar (requiere confirmación)
curl -X POST http://localhost/falabella/api/clean.php \
     -H "Content-Type: application/json" \
     -d '{"confirm": true}'
```

## API Endpoints

| Método | Endpoint           | Descripción                                  |
|--------|--------------------|----------------------------------------------|
| POST   | `/api/sync.php`    | Sincroniza las 3 tiendas vía Falabella API   |
| GET    | `/api/get_catalog.php` | Catálogo unificado JSON con filtros      |
| POST   | `/api/clean.php`   | Vacía productos e inventarios                |

### `get_catalog.php` — Parámetros GET

| Parámetro | Tipo   | Descripción                                     |
|-----------|--------|-------------------------------------------------|
| `q`       | string | Búsqueda libre en título, SKU o modelo          |
| `store`   | string | Nombre exacto de tienda (case-insensitive)      |
| `status`  | string | Estado: `active`, `inactive`, `deleted`, etc.   |

## Seguridad

- Las API Keys **nunca** se almacenan en texto plano: solo el hash SHA-256 se guarda en la base de datos.
- Todos los endpoints de escritura (sync, clean) requieren **método POST**.
- `clean.php` requiere body `{"confirm": true}` para evitar limpiezas accidentales.
- Todo el SQL usa **prepared statements** via PDO.
- HTML del frontend es sanitizado con `escHtml()` antes de insertarse en el DOM.

## Tecnologías

- **Backend**: PHP 8.1, PDO, cURL
- **Base de datos**: MySQL / MariaDB
- **Frontend**: HTML5 semántico, CSS3 (Custom Properties), JavaScript ES2020+ (IIFE)
- **Fuente**: Inter (Google Fonts)
- **Sin dependencias de terceros** (ni Composer ni npm requeridos)
