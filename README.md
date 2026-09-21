# Falabella Unified Multi-Store Catalog

Dashboard web para sincronizar y visualizar el catálogo de productos de 3 cuentas de Falabella Seller Center en una sola interfaz.

## Estructura del Proyecto Modular

```
falabella/
├── .env                    ← Variables de entorno y credenciales (ignorado en Git)
├── .env.example            ← Plantilla de configuración limpia para versionar
├── .gitignore
├── docker-compose.yml      ← Orquestación de contenedores (App PHP + MySQL)
├── Dockerfile              ← Imagen PHP 8.2 con Apache y extensiones
├── config/
│   └── config.php          ← Cargador central de .env y constantes
├── db/
│   └── schema.sql          ← Script SQL de creación e inicialización de tablas
├── src/                    ← Servicios backend compartidos (Database, FeedService, etc.)
│
├── modules/                ← 📁 Arquitectura Modular Autónoma por Sección
│   ├── core/               ← Vistas, scripts y estilos globales compartidos
│   ├── catalog/            ← Módulo: Catálogo Unificado (views, frontend, backend)
│   ├── stock/              ← Módulo: Carga de Stock y Lady Genny (views, frontend, backend)
│   ├── status/             ← Módulo: Activación Masiva, Emergencia y Test (views, frontend, backend)
│   └── feeds/              ← Módulo: Historial de Envíos (views, frontend, backend)
│
├── api/                    ← Proxies retrocompatibles que delegan a modules/<modulo>/backend/
└── public/
    ├── index.php           ← Punto de entrada principal modular
    ├── css/styles.css      ← Estilos base del sistema
    └── js/app.js           ← Script coordinado / retrocompatible
```

## Levantamiento Rápido con Docker (Recomendado)

1. **Configurar variables de entorno**:
   ```bash
   cp .env.example .env
   # Completar .env con las API Keys de Falabella y datos de base de datos
   ```

2. **Levantar el entorno**:
   ```bash
   docker compose up -d --build
   ```

3. **Acceder a la aplicación**:
   - Dashboard Web: **http://localhost:8080**
   - Base de Datos MySQL: `localhost:3307` (Usuario: `falabella`, Base de datos: `falabella_catalog`)

---

## Flujo de Trabajo en Equipo sin Conflictos de Git

Cada desarrollador puede trabajar simultáneamente en una sección sin toparse:
- Si desarrollas **Stock**, modifica únicamente archivos dentro de `modules/stock/`.
- Si tu compañero desarrolla **Catálogo**, modifica únicamente dentro de `modules/catalog/`.
- Al realizar `git merge` o `git pull`, los cambios nunca colisionarán porque están en rutas aisladas.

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
