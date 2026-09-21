-- ================================================================
-- Falabella Unified Multi-Store Catalog
-- Schema SQL (compatible MySQL 5.7+ / MariaDB 10.3+ / PostgreSQL 13+)
-- ================================================================

-- Crear la base de datos si no existe (MySQL/MariaDB)
-- CREATE DATABASE IF NOT EXISTS falabella_catalog
--   CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
-- USE falabella_catalog;

-- ================================================================
-- Tabla: stores
-- Registra las cuentas de vendedor de Falabella Seller Center.
-- ================================================================
CREATE TABLE IF NOT EXISTS stores (
    id           INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    name         VARCHAR(120)    NOT NULL COMMENT 'Nombre descriptivo de la tienda',
    user_id      VARCHAR(180)    NOT NULL COMMENT 'Email / UserID en Falabella API',
    api_key_hash VARCHAR(64)     NOT NULL COMMENT 'SHA-256 del ApiKey real (nunca texto plano)',
    is_active    TINYINT(1)      NOT NULL DEFAULT 1,
    created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY  (id),
    UNIQUE KEY   uq_stores_user_id (user_id)
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='Cuentas de Falabella Seller Center';


-- ================================================================
-- Tabla: products
-- Catálogo maestro unificado agrupado por parent_sku / model.
-- ================================================================
CREATE TABLE IF NOT EXISTS products (
    id           INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    parent_sku   VARCHAR(120)    NOT NULL COMMENT 'SellerSku del producto padre o Model',
    model        VARCHAR(120)        NULL COMMENT 'Modelo del producto (puede repetirse)',
    title        VARCHAR(500)    NOT NULL,
    brand        VARCHAR(180)        NULL,
    category     VARCHAR(180)        NULL,
    image_url    TEXT                NULL,
    created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY  (id),
    UNIQUE KEY   uq_products_parent_sku (parent_sku),
    INDEX        idx_products_model     (model),
    FULLTEXT KEY ft_products_title      (title)
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='Catálogo unificado de productos (un registro por parent_sku)';


-- ================================================================
-- Tabla: store_inventory
-- Inventario por tienda para cada producto.
-- ================================================================
CREATE TABLE IF NOT EXISTS store_inventory (
    id             INT UNSIGNED       NOT NULL AUTO_INCREMENT,
    store_id       INT UNSIGNED       NOT NULL,
    product_id     INT UNSIGNED       NOT NULL,
    seller_sku     VARCHAR(120)       NOT NULL COMMENT 'SKU del vendedor en esta tienda',
    shop_sku       VARCHAR(120)           NULL COMMENT 'ShopSku asignado por Falabella',
    falabella_url  TEXT                   NULL COMMENT 'URL directa al producto en Falabella.com',
    stock          INT                NOT NULL DEFAULT 0,
    regular_price  DECIMAL(12, 2)         NULL COMMENT 'Precio normal (sin oferta)',
    sale_price     DECIMAL(12, 2)         NULL COMMENT 'Precio de oferta',
    status         ENUM(
                       'active',
                       'inactive',
                       'deleted',
                       'image_missing',
                       'pending'
                   )                  NOT NULL DEFAULT 'active',
    content_score  INT UNSIGNED           NULL COMMENT 'Puntaje de contenido Falabella (0-100)',
    qc_status      VARCHAR(50)            NULL COMMENT 'Estado de control de calidad (approved, pending, rejected)',
    last_synced_at DATETIME           NOT NULL DEFAULT CURRENT_TIMESTAMP
                                      ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY    (id),
    UNIQUE KEY     uq_inventory_store_sku     (store_id, seller_sku),
    INDEX          idx_inventory_store_id     (store_id),
    INDEX          idx_inventory_product_id   (product_id),
    INDEX          idx_inventory_status       (status),

    CONSTRAINT fk_inventory_store
        FOREIGN KEY (store_id)
        REFERENCES  stores (id)
        ON DELETE CASCADE
        ON UPDATE CASCADE,

    CONSTRAINT fk_inventory_product
        FOREIGN KEY (product_id)
        REFERENCES  products (id)
        ON DELETE CASCADE
        ON UPDATE CASCADE
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='Inventario por tienda: precio, stock y estado de cada producto';


-- ================================================================
-- Tabla: sync_logs
-- Registro de cada sincronización ejecutada.
-- ================================================================
CREATE TABLE IF NOT EXISTS sync_logs (
    id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    store_id        INT UNSIGNED      NULL COMMENT 'NULL = sincronización global',
    total_fetched   INT           NOT NULL DEFAULT 0,
    total_upserted  INT           NOT NULL DEFAULT 0,
    total_errors    INT           NOT NULL DEFAULT 0,
    duration_ms     INT           NOT NULL DEFAULT 0,
    status          ENUM('success', 'partial', 'error') NOT NULL DEFAULT 'success',
    notes           TEXT              NULL,
    created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    INDEX       idx_sync_logs_store_id  (store_id),
    INDEX       idx_sync_logs_created   (created_at),

    CONSTRAINT fk_sync_logs_store
        FOREIGN KEY (store_id)
        REFERENCES  stores (id)
        ON DELETE SET NULL
        ON UPDATE CASCADE
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='Historial de sincronizaciones';


-- ================================================================
-- Tabla: feed_logs
-- Registro de feeds XML despachados a la API de Falabella.
-- ================================================================
CREATE TABLE IF NOT EXISTS feed_logs (
    id            INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    store_id      INT UNSIGNED  NOT NULL,
    feed_id       VARCHAR(120)  NOT NULL COMMENT 'Feed ID devuelto por Falabella Seller Center',
    feed_type     VARCHAR(50)   NOT NULL COMMENT 'stock_update | status_update | single_test',
    total_items   INT           NOT NULL DEFAULT 0,
    status        VARCHAR(50)   NOT NULL DEFAULT 'Queued',
    payload_xml   MEDIUMTEXT        NULL COMMENT 'Payload XML enviado',
    response_raw  TEXT              NULL COMMENT 'Respuesta de la API de Falabella',
    created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    INDEX       idx_feed_logs_store   (store_id),
    INDEX       idx_feed_logs_feed_id (feed_id),
    INDEX       idx_feed_logs_created (created_at),

    CONSTRAINT fk_feed_logs_store
        FOREIGN KEY (store_id)
        REFERENCES  stores (id)
        ON DELETE CASCADE
        ON UPDATE CASCADE
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='Historial de feeds despachados a Falabella';

