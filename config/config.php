<?php

declare(strict_types=1);

/**
 * config.php — Configuración central del módulo.
 *
 * Carga variables desde el archivo .env ubicado en la raíz del proyecto
 * y expone las credenciales de las tiendas y la conexión a la base de datos.
 *
 * Buenas prácticas:
 *  - Las API keys NUNCA se exponen en código fuente; se leen desde .env.
 *  - Se lanza una excepción descriptiva si falta alguna variable crítica.
 */

// ── Cargar .env ──────────────────────────────────────────────────────────────

/**
 * Parsea el archivo .env sin dependencias externas.
 * Solo carga las variables que aún NO estén definidas en el entorno
 * (Docker las inyecta vía `environment:` en docker-compose.yml).
 */
function loadEnv(string $path): void
{
    if (!file_exists($path)) {
        return; // En Docker las vars llegan por el entorno del sistema
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (!str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = array_map('trim', explode('=', $line, 2));
        // No sobreescribir variables ya definidas por el entorno (Docker)
        if ($key !== '' && getenv($key) === false && !isset($_ENV[$key])) {
            $_ENV[$key] = $value;
            putenv("{$key}={$value}");
        }
    }
}

loadEnv(dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env');

// ── Helper: leer variable de entorno obligatoria ───────────────────────────

function env(string $key, mixed $default = null): mixed
{
    $value = $_ENV[$key] ?? getenv($key);
    if ($value === false) {
        if ($default !== null) {
            return $default;
        }
        throw new RuntimeException("Variable de entorno requerida no definida: [{$key}]");
    }
    return $value;
}

// ── Configuración de la base de datos ────────────────────────────────────────

define('DB_CONFIG', [
    'host'    => env('DB_HOST', '127.0.0.1'),
    'port'    => (int) env('DB_PORT', 3306),
    'dbname'  => env('DB_NAME'),
    'user'    => env('DB_USER'),
    'pass'    => env('DB_PASS', ''),
    'charset' => 'utf8mb4',
]);

// ── Configuración de la API de Falabella ─────────────────────────────────────

define('FALABELLA_API_URL',     env('FALABELLA_API_URL',     'https://sellercenter.falabella.com/?'));
define('FALABELLA_API_VERSION', env('FALABELLA_API_VERSION', '1.0'));
define('FALABELLA_SYNC_LIMIT',  (int) env('FALABELLA_SYNC_LIMIT', 100));

// ── Cuentas de tiendas ───────────────────────────────────────────────────────
// Cada elemento es: [name, user_id, api_key]
// Las claves se guardan en .env y NUNCA en este archivo.

define('FALABELLA_ACCOUNTS', [
    [
        'name'    => env('FALABELLA_ACCOUNT_1_NAME'),
        'user_id' => env('FALABELLA_ACCOUNT_1_USER_ID'),
        'api_key' => env('FALABELLA_ACCOUNT_1_API_KEY'),
    ],
    [
        'name'    => env('FALABELLA_ACCOUNT_2_NAME'),
        'user_id' => env('FALABELLA_ACCOUNT_2_USER_ID'),
        'api_key' => env('FALABELLA_ACCOUNT_2_API_KEY'),
    ],
    [
        'name'    => env('FALABELLA_ACCOUNT_3_NAME'),
        'user_id' => env('FALABELLA_ACCOUNT_3_USER_ID'),
        'api_key' => env('FALABELLA_ACCOUNT_3_API_KEY'),
    ],
]);
