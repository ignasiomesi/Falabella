@echo off
chcp 65001 > nul
echo ========================================================
echo   Falabella Unified Catalog - Auto Sincronización
echo ========================================================
echo Ejecutando sincronización incremental con Falabella...
docker exec falabella_app php /var/www/html/bin/auto_sync.php
echo.
echo ========================================================
echo   Sincronización completada exitosamente.
echo ========================================================
timeout /t 5
