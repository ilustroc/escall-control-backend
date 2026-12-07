<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Protección contra conexiones accidentales a bases de datos productivas.
 * Inspirada en el patrón DatabaseGuard de Escall-Production.
 */
class DatabaseGuard
{
    public const DEFAULT_BLOCKED = [
        'escarperu_production',
        'escarperu_software',
        'escall',
    ];

    /**
     * Valida que la base de datos activa no pertenezca a la lista bloqueada
     * y que esté permitida para el entorno actual.
     */
    public static function assertSafeDatabase(?string $connection = null): string
    {
        $conn = DB::connection($connection);
        $driver = $conn->getDriverName();

        if ($driver === 'sqlite') {
            return (string) $conn->getDatabaseName();
        }

        $row = $conn->selectOne('SELECT DATABASE() AS db');
        $activeDb = strtolower(trim((string) ($row->db ?? $conn->getDatabaseName())));

        $blockedRaw = (string) env('ESCALL_BLOCKED_DATABASES', implode(',', self::DEFAULT_BLOCKED));
        $blocked = array_filter(array_map(
            static fn (string $s) => strtolower(trim($s)),
            explode(',', $blockedRaw)
        ));

        if ($activeDb !== '' && in_array($activeDb, $blocked, true)) {
            throw new RuntimeException(
                "DatabaseGuard bloqueó la operación sobre la base de datos protegida '{$activeDb}'."
            );
        }

        $allowedRaw = trim((string) env('ESCALL_ALLOWED_DATABASES', ''));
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
}
