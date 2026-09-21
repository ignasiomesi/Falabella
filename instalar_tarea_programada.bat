@echo off
chcp 65001 > nul
echo ===================================================================
echo   Registrar Sincronización Automática Falabella (Cada 15 minutos)
echo ===================================================================
echo.

set TASK_NAME=FalabellaCatalogSync
set BAT_PATH=%~dp0auto_sync.bat

echo Registrando tarea programada '%TASK_NAME%' en Windows...
schtasks /create /tn "%TASK_NAME%" /tr "\"%BAT_PATH%\"" /sc minute /mo 15 /f

if %ERRORLEVEL% EQU 0 (
    echo.
    echo [OK] Tarea programada '%TASK_NAME%' registrada con éxito.
    echo      Se ejecutará silenciosamente cada 15 minutos.
) else (
    echo.
    echo [AVISO] Si solicitó permisos de Administrador, por favor ejecuta
    echo         este archivo como Administrador (clic derecho ^> Ejecutar como Administrador).
)

echo.
pause
