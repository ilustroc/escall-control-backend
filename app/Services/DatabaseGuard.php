<?php

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Protección contra escrituras, migraciones o consultas mutantes sobre bases de datos productivas.
 * - Bloquea escrituras sobre escarperu_production, escarperu_software y ESCALL.
 * - Fuerza modo estrictamente solo lectura (SELECT / SHOW / DESCRIBE / EXPLAIN / WITH) en production_readonly.
 */
class DatabaseGuard
{
    public const DEFAULT_BLOCKED = [
        'escarperu_production',
        'escarperu_software',
        'escall',
    ];

    public const MIGRATION_COMMANDS = [
        'migrate',
        'migrate:fresh',
        'migrate:install',
        'migrate:refresh',
        'migrate:reset',
        'migrate:rollback',
        'db:seed',
        'db:wipe',
    ];

    /**
     * Valida que la base de datos activa para operaciones de lectura/escritura (escarperu_control)
     * no pertenezca a la lista bloqueada y esté autorizada en ESCALL_ALLOWED_DATABASES.
     */
    public static function assertSafeDatabase(?string $connection = null): string
    {
        $connName = $connection ?? config('database.default');
        if ($connName === 'production_readonly' || $connName === config('escall.production_readonly_connection')) {
            throw new RuntimeException(
                "DatabaseGuard bloqueó la operación de escritura sobre la conexión de solo lectura '{$connName}'."
            );
        }

        $conn = DB::connection($connName);
        $driver = $conn->getDriverName();

        if ($driver === 'sqlite') {
            return (string) $conn->getDatabaseName();
        }

        $row = $conn->selectOne('SELECT DATABASE() AS db');
        $activeDb = strtolower(trim((string) ($row->db ?? $conn->getDatabaseName())));

        $blockedRaw = (string) config('escall.blocked_databases', implode(',', self::DEFAULT_BLOCKED));
        $blocked = array_filter(array_map(
            static fn (string $s) => strtolower(trim($s)),
            explode(',', $blockedRaw)
        ));

        if ($activeDb !== '' && in_array($activeDb, $blocked, true)) {
            throw new RuntimeException(
                "DatabaseGuard bloqueó la operación sobre la base de datos protegida '{$activeDb}'."
            );
        }

        $allowedRaw = trim((string) config('escall.allowed_databases', ''));
        if ($allowedRaw !== '') {
            $allowed = array_filter(array_map(
                static fn (string $s) => strtolower(trim($s)),
                explode(',', $allowedRaw)
            ));
            if ($activeDb !== '' && ! in_array($activeDb, $allowed, true)) {
                throw new RuntimeException(
                    "DatabaseGuard rechazó la base de datos '{$activeDb}' porque no está en ESCALL_ALLOWED_DATABASES."
                );
            }
        }

        return $activeDb;
    }

    /**
     * Bloquea cualquier sentencia SQL que no sea de lectura estricta en conexiones marcadas read_only.
     */
    public static function assertReadOnlyQuery(string $sql, string $connectionName): void
    {
        $isReadOnlyConn = $connectionName === 'production_readonly'
            || (bool) config("database.connections.{$connectionName}.read_only", false);

        if (! $isReadOnlyConn) {
            return;
        }

        // Normalizar comentarios SQL iniciales y espacios
        $cleaned = preg_replace('/^\s*(?:--[^\n]*\n|\/\*.*?\*\/\s*)*/s', '', $sql) ?? $sql;
        $trimmed = ltrim($cleaned);

        if ($trimmed === '') {
            return;
        }

        // Permitir únicamente sentencias de lectura pura (o PRAGMA de lectura en SQLite para tests)
        if (! preg_match('/^(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN|WITH|PRAGMA\s+table_info)\b/i', $trimmed)) {
            throw new RuntimeException(
                "DatabaseGuard bloqueó una sentencia de escritura o DDL sobre la conexión de solo lectura '{$connectionName}'."
            );
        }

        // Bloquear cláusulas mutantes o múltiples sentencias encadenadas
        if (preg_match('/;\s*(INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE|CREATE|REPLACE|GRANT|REVOKE|CALL|RENAME|LOCK)\b/i', $trimmed)) {
            throw new RuntimeException(
                "DatabaseGuard bloqueó sentencias SQL compuestas o mutantes sobre '{$connectionName}'."
            );
        }

        if (preg_match('/\b(INTO\s+OUTFILE|INTO\s+DUMPFILE|FOR\s+UPDATE|LOCK\s+IN\s+SHARE\s+MODE)\b/i', $trimmed)) {
            throw new RuntimeException(
                "DatabaseGuard bloqueó bloqueo de filas o escritura de archivo sobre '{$connectionName}'."
            );
        }
    }

    /**
     * Previene la ejecución accidental de migraciones o seeders sobre escarperu_production.
     */
    public static function assertMigrationAllowed(?string $command, ?string $targetConnection = null): void
    {
        if (! $command || ! in_array($command, self::MIGRATION_COMMANDS, true)) {
            return;
        }

        $connName = $targetConnection ?: (string) config('database.default');
        if ($connName === 'production_readonly' || (bool) config("database.connections.{$connName}.read_only", false)) {
            throw new RuntimeException(
                "DatabaseGuard bloqueó el comando '{$command}' sobre la conexión de solo lectura '{$connName}'."
            );
        }

        $dbName = strtolower(trim((string) config("database.connections.{$connName}.database", '')));
        $blockedRaw = (string) config('escall.blocked_databases', implode(',', self::DEFAULT_BLOCKED));
        $blocked = array_filter(array_map(
            static fn (string $s) => strtolower(trim($s)),
            explode(',', $blockedRaw)
        ));

        if ($dbName !== '' && in_array($dbName, $blocked, true)) {
            throw new RuntimeException(
                "DatabaseGuard bloqueó el comando '{$command}' porque apunta a la base protegida '{$dbName}'."
            );
        }
    }

    /**
     * Adjunta el guardia beforeExecuting a cualquier conexión marcada como solo lectura.
     */
    public static function attachReadOnlyGuard(Connection $connection): void
    {
        $connName = (string) $connection->getName();
        $isReadOnly = $connName === 'production_readonly'
            || (bool) config("database.connections.{$connName}.read_only", false);

        if (! $isReadOnly) {
            return;
        }

        $connection->beforeExecuting(function (string $query, array $bindings, Connection $conn): void {
            self::assertReadOnlyQuery($query, (string) $conn->getName());
        });
    }
}
