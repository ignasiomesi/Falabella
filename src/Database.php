<?php

declare(strict_types=1);

/**
 * Database.php — Singleton PDO con helpers de acceso a datos.
 *
 * Buenas prácticas:
 *  - Patrón Singleton: una sola conexión por ciclo de vida del script.
 *  - PDO con prepare/execute para todo el SQL (previene SQLi).
 *  - Errores en modo EXCEPTION para captura explícita.
 *  - Charset utf8mb4 configurado a nivel de DSN.
 */

class Database
{
    private static ?Database $instance = null;
    private PDO $pdo;

    // ── Constructor privado (Singleton) ──────────────────────────────────────

    private function __construct(array $config)
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $config['host'],
            $config['port'],
            $config['dbname'],
            $config['charset']
        );

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,   // Prepared statements reales
        ];

        $this->pdo = new PDO($dsn, $config['user'], $config['pass'], $options);
    }

    // ── Acceso al Singleton ──────────────────────────────────────────────────

    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self(DB_CONFIG);
        }
        return self::$instance;
    }

    // Prevenir copia y clonación del singleton
    private function __clone() {}
    public function __wakeup(): void
    {
        throw new RuntimeException('No se puede deserializar el singleton Database.');
    }

    // ── Acceso directo al objeto PDO ─────────────────────────────────────────

    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    // ── Helper: ejecutar consulta con parámetros ─────────────────────────────

    /**
     * Ejecuta un statement preparado y retorna el PDOStatement.
     *
     * @param string $sql    Consulta SQL con placeholders :name o ?
     * @param array  $params Parámetros indexados o asociativos
     */
    public function query(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    // ── Helper: obtener todas las filas ─────────────────────────────────────

    /** @return array<int, array<string, mixed>> */
    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->query($sql, $params)->fetchAll();
    }

    // ── Helper: obtener una sola fila ────────────────────────────────────────

    /** @return array<string, mixed>|false */
    public function fetchOne(string $sql, array $params = []): array|false
    {
        return $this->query($sql, $params)->fetch();
    }

    // ── Helper: INSERT y retornar último ID ──────────────────────────────────

    public function insert(string $sql, array $params = []): string
    {
        $this->query($sql, $params);
        return $this->pdo->lastInsertId();
    }

    // ── Helper: transacciones ────────────────────────────────────────────────

    public function beginTransaction(): void
    {
        $this->pdo->beginTransaction();
    }

    public function commit(): void
    {
        $this->pdo->commit();
    }

    public function inTransaction(): bool
    {
        return $this->pdo->inTransaction();
    }

    public function rollback(): void
    {
        $this->pdo->rollBack();
    }
}
