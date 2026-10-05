-- ================================================================
-- Migración: Módulo de Actualización de Precios
-- Archivo: db/migrations/001_price_module.sql
-- Compatibilidad: MySQL 5.7+ / MariaDB 10.3+
-- ================================================================

-- Ampliar el campo feed_type para incluir los tipos de precio
-- (La columna ya es VARCHAR(50), lo que es suficiente)

-- Crear índice adicional en store_inventory para búsquedas por seller_sku
-- (ya existe la clave única uq_inventory_store_sku, pero agregamos uno simple)
CREATE INDEX IF NOT EXISTS idx_inventory_seller_sku
  ON store_inventory (seller_sku);

-- Tabla auxiliar: precio_update_logs
-- Registro de cada actualización de precio ejecutada (unitaria o masiva)
CREATE TABLE IF NOT EXISTS precio_update_logs (
    id              INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    source          ENUM('unit','bulk')  NOT NULL COMMENT 'Origen del update',
    dry_run         TINYINT(1)      NOT NULL DEFAULT 1 COMMENT '1 = simulación, 0 = real',
    total_valid     INT             NOT NULL DEFAULT 0,
    total_rejected  INT             NOT NULL DEFAULT 0,
    total_expanded  INT             NOT NULL DEFAULT 0 COMMENT 'SKUs expandidos desde padres',
    min_price       INT UNSIGNED        NULL COMMENT 'Precio mínimo detectado en CLP',
    max_discount_pct DECIMAL(5,2)       NULL COMMENT 'Descuento máximo en %',
    file_name       VARCHAR(255)        NULL COMMENT 'Nombre del archivo (bulk)',
    feed_logs_ids   TEXT               NULL COMMENT 'IDs de feed_logs relacionados (JSON)',
    operator_token  VARCHAR(16)        NULL COMMENT 'Primeros 8 chars del admin token (auditoría)',
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    INDEX idx_precio_logs_created  (created_at),
    INDEX idx_precio_logs_source   (source),
    INDEX idx_precio_logs_dry_run  (dry_run)
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='Historial de actualizaciones de precios (unitarias y masivas)';
