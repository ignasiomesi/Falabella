FROM php:8.2-apache

# ── Instalar extensiones PHP necesarias ─────────────────────────────
RUN apt-get update && apt-get install -y --no-install-recommends \
        libpng-dev \
        libjpeg-dev \
        libicu-dev \
        libzip-dev \
        && docker-php-ext-install \
            pdo \
            pdo_mysql \
            intl \
            zip \
        && apt-get clean \
        && rm -rf /var/lib/apt/lists/*

# ── Habilitar mod_rewrite de Apache ─────────────────────────────────
RUN a2enmod rewrite

# ── Configurar Apache VirtualHost ──────────────────────────────────
# DocumentRoot → /public  +  Alias /api/ → /api/ (fuera del docroot)
RUN cat > /etc/apache2/sites-available/000-default.conf << 'EOF'
<VirtualHost *:80>
    ServerAdmin webmaster@localhost
    DocumentRoot /var/www/html/public

    # Alias para que /api/* apunte a la carpeta api/ real
    Alias /api /var/www/html/api
    # Alias para que /modules/* apunte a la carpeta modules/ real
    Alias /modules /var/www/html/modules

    <Directory /var/www/html/public>
        Options Indexes FollowSymLinks
        AllowOverride All
        Require all granted
        DirectoryIndex index.php index.html
    </Directory>

    <Directory /var/www/html/api>
        Options FollowSymLinks
        AllowOverride None
        Require all granted
    </Directory>

    <Directory /var/www/html/modules>
        Options FollowSymLinks
        AllowOverride None
        Require all granted
    </Directory>

    ErrorLog ${APACHE_LOG_DIR}/error.log
    CustomLog ${APACHE_LOG_DIR}/access.log combined
</VirtualHost>
EOF

# ── PHP ini para producción-like ─────────────────────────────────────
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && echo "display_errors = Off" >> "$PHP_INI_DIR/php.ini" \
    && echo "log_errors = On"      >> "$PHP_INI_DIR/php.ini" \
    && echo "error_log = /var/log/apache2/php_errors.log" >> "$PHP_INI_DIR/php.ini"

# ── Copiar código fuente ─────────────────────────────────────────────
COPY . /var/www/html/

# ── Permisos correctos ───────────────────────────────────────────────
RUN chown -R www-data:www-data /var/www/html \
    && chmod -R 755 /var/www/html

EXPOSE 80
