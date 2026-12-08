<?php

namespace App\Services\Production;

use App\Services\DatabaseGuard;
use App\Support\OfficialTypificationCatalog;
use Carbon\Carbon;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Motor ETL endurecido para importar físicamente datos operativos desde
 * escarperu_production (production_readonly) hacia escarperu_control (mysql).
 *
 * Garantías:
 * - Verifica SELECT DATABASE(), CURRENT_USER() y SHOW GRANTS FOR CURRENT_USER() en origen (solo SELECT).
 * - Límite superior fijo MAX(id) por etapa y corrida; filtros (--from/--to/--limit/--from-id) no avanzan el cursor global.
 * - Preserva longitudes completas (documento 64, teléfono 64, cuenta 150, entidad 255) y precisión DECIMAL(20,6).
 * - Cero consultas repetidas a information_schema por fila; precarga por lotes optimizada para >125k filas.
 * - Excepciones y rechazos 100% sanitizados (sin SQL crudo ni PII).
 * - Versiones históricas nunca sobrescriben estados ni saldos vigentes.
 */
class ProductionDataImportService
{
    public const LOCK_KEY = 'escall:production-data-import:lock';

    /** @var array<string, array{0: int, 1: string, 2: string, 3: bool}> 17 tipificaciones oficiales de Escall-Production */
    public const OFFICIAL_PALETA = [
        'CAN' => [1, 'CANCELACION TOTAL', 'CD', false],
        'PPC' => [2, 'CANCELACION TOTAL', 'CD', true],
        'PPM' => [3, 'ACUERDO EN CUOTAS', 'CD', true],
        'PAR' => [4, 'A CUENTA EN BASE A ACUERDO', 'CD', true],
        'RPP' => [5, 'SEGUIMIENTO A UN PAGO VIGENTE', 'CD', false],
        'TAT' => [6, 'FUTURO PAGO SIN CONFIRMAR', 'CD', true],
        'VLL' => [7, 'SOLICITA VOLVER A LLAMAR', 'CD', false],
        'REC' => [8, 'RECLAMO', 'CD', false],
        'REN' => [9, 'RENUENTE', 'CD', false],
        'MCT' => [10, 'FAMILIAR O TERCERO', 'CI', false],
        'FAL' => [11, 'FALLECIDO', 'CI', false],
        'NTT' => [12, 'SIN IDENTIFICAR SI ES TITULAR O TERCERO', 'CI', false],
        'HOM' => [13, 'HOMONIMIA', 'IL', false],
        'DES' => [14, 'DESCONOCIDO', 'IL', false],
        'GRB' => [15, 'CASILLA DE VOZ', 'NC', false],
        'ILC' => [16, 'NRO. INCORRECTO, NO EXISTE, SUSPENDIDO O FUERA DE SERVICIO', 'IL', false],
        'NOC' => [17, 'SIN EXITO DE CONTACTABILIDAD', 'NC', false],
    ];

    /** @var array<string, string> 19 equivalencias historicas oficiales de Escall-Production */
    public const OFFICIAL_ALIASES = [
        'NO CONTESTA' => 'NOC',
        'TITULAR SOLICITA VOLVER A LLAMAR' => 'VLL',
        'NUMERO EQUIVOCADO' => 'ILC',
        'ENCARGO EN DOMICILIO(PAPA, MAMA, HERMANOS, CONYUGUE)' => 'MCT',
        'ENCARGO EN TERCEROS(OTROS FAMILIARES Y AMISTADOES)' => 'MCT',
        'BUZON DE VOZ' => 'GRB',
        'TITULAR NO QUIERE PAGAR' => 'REN',
        'RECLAMO' => 'REC',
        'FALLECIDO' => 'FAL',
        'WHATSAPP - EQUVOCADO' => 'ILC',
        'SEGUIMIENTO' => 'TAT',
        'NEGOCIACION' => 'TAT',
        'RECORDATORIO DE PAGO' => 'RPP',
        'PROMESA DE PAGO' => 'TAT',
        'ILOCALIZADO' => 'ILC',
        'CANCELACION' => 'CAN',
        'CONVENIO DE PAGO' => 'PPM',
        'PAGO PARCIAL' => 'PAR',
        'TITULAR REALIZA PROPUESTA DE PAGO' => 'TAT',
    ];

    protected string $sourceConnName;

    protected string $targetConnName;

    /** @var array<int, int> source cartera_id => target portfolio_id */
    protected array $carteraMap = [];

    /** @var array<string, int> normalized portfolio name/alias => target portfolio_id */
    protected array $portfolioLookup = [];

    /** @var array<int, array{period_id: int, is_active: bool, periodo: string}> */
    protected array $versionMap = [];

    /** @var array<string, array{id: int, generates_promise: bool}> normalized tipificacion => contact_result */
    protected array $tipificacionLookup = [];

    /** @var array<string, int> normalized advisor code/name => target advisor_id */
    protected array $advisorLookup = [];

    protected bool $hasClientProvinceCol = false;

    protected bool $hasClientDistrictCol = false;

    public function __construct()
    {
        $this->sourceConnName = (string) config('escall.production_readonly_connection', 'production_readonly');
        $this->targetConnName = (string) config('database.default', 'mysql');
    }

    public function run(array $options = []): array
    {
        $scope = strtolower((string) ($options['only'] ?? 'all'));
        if (! in_array($scope, ['clients', 'interactions', 'all'], true)) {
            throw new RuntimeException("Alcance no válido (--only): {$scope}. Use clients, interactions o all.");
        }

        $batchSize = max(1, min((int) ($options['batch'] ?? 1000), 5000));
        $dryRun = (bool) ($options['dry_run'] ?? false);
        $from = ! empty($options['from']) ? Carbon::parse((string) $options['from'])->startOfDay()->toDateTimeString() : null;
        $to = ! empty($options['to']) ? Carbon::parse((string) $options['to'])->endOfDay()->toDateTimeString() : null;
        $limit = isset($options['limit']) && (int) $options['limit'] > 0 ? (int) $options['limit'] : null;
        $fromId = isset($options['from_id']) && (int) $options['from_id'] > 0 ? (int) $options['from_id'] : null;
        $resetCursor = (bool) ($options['reset_cursor'] ?? false);

        if (! empty($options['source_connection'])) {
            $this->sourceConnName = (string) $options['source_connection'];
        }
        if (! empty($options['target_connection'])) {
            $this->targetConnName = (string) $options['target_connection'];
        }

        $lock = Cache::lock(self::LOCK_KEY, 3600);
        if (! $lock->get()) {
            throw new RuntimeException('Ya existe una importación productiva en ejecución. Espere a que finalice.');
        }

        $t0 = microtime(true);
        $startedAt = Carbon::now('America/Lima');
        $runId = null;

        try {
            $identities = $this->verifyConnections();

            $this->sourceDb()->disableQueryLog();
            $this->targetDb()->disableQueryLog();

            // Cachear columnas opcionales UNA SOLA VEZ (cero consultas information_schema por fila)
            $targetSchema = Schema::connection($this->targetConnName);
            $this->hasClientProvinceCol = $targetSchema->hasColumn('clients', 'province');
            $this->hasClientDistrictCol = $targetSchema->hasColumn('clients', 'district');

            if (! $dryRun) {
                $runId = (int) $this->targetDb()->table('production_import_runs')->insertGetId([
                    'scope' => $scope,
                    'is_dry_run' => false,
                    'status' => 'running',
                    'source_database' => $identities['source_database'],
                    'source_user' => $identities['source_user'],
                    'target_database' => $identities['target_database'],
                    'target_user' => $identities['target_user'],
                    'batch_size' => $batchSize,
                    'started_at' => $startedAt->toDateTimeString(),
                    'created_at' => $startedAt->toDateTimeString(),
                    'updated_at' => $startedAt->toDateTimeString(),
                ]);
            }

            $stats = [
                'scope' => $scope,
                'dry_run' => $dryRun,
                'run_id' => $runId,
                'connections' => $identities,
                'catalogs' => [
                    'portfolios' => 0,
                    'portfolio_aliases' => 0,
                    'periods' => 0,
                    'contact_results' => 0,
                    'contact_result_aliases' => 0,
                ],
                'bounds' => [],
                'cursor_advanced' => [],
                'read' => 0,
                'inserted' => 0,
                'updated' => 0,
                'skipped' => 0,
                'rejected' => 0,
                'promises_upserted' => 0,
                'rejections_by_reason' => [],
                'parity' => [],
            ];

            $this->syncCatalogs($dryRun, $stats);
            $this->loadAdvisorLookup();

            if ($scope === 'clients' || $scope === 'all') {
                $this->importAssignmentsAndClients($batchSize, $dryRun, $limit, $fromId, $resetCursor, $runId, $stats);
            }

            if ($scope === 'interactions' || $scope === 'all') {
                $this->importInteractionsAndPromises($batchSize, $dryRun, $from, $to, $limit, $fromId, $resetCursor, $runId, $stats);
            }

            $stats['parity'] = $this->computeParitySummary();
            $stats['duration_ms'] = (int) round((microtime(true) - $t0) * 1000);

            if (! $dryRun && $runId !== null) {
                $this->targetDb()->table('production_import_runs')->where('id', $runId)->update([
                    'status' => 'completed',
                    'read_count' => $stats['read'],
                    'inserted_count' => $stats['inserted'],
                    'updated_count' => $stats['updated'],
                    'skipped_count' => $stats['skipped'],
                    'rejected_count' => $stats['rejected'],
                    'parity_summary' => json_encode($stats['parity']),
                    'duration_ms' => $stats['duration_ms'],
                    'finished_at' => Carbon::now('America/Lima')->toDateTimeString(),
                    'updated_at' => Carbon::now('America/Lima')->toDateTimeString(),
                ]);
            }

            return $stats;
        } catch (Throwable $e) {
            $safeError = self::sanitizeTechnicalError($e);
            if (! $dryRun && $runId !== null) {
                $this->targetDb()->table('production_import_runs')->where('id', $runId)->update([
                    'status' => 'failed',
                    'error_summary' => $safeError,
                    'duration_ms' => (int) round((microtime(true) - $t0) * 1000),
                    'finished_at' => Carbon::now('America/Lima')->toDateTimeString(),
                    'updated_at' => Carbon::now('America/Lima')->toDateTimeString(),
                ]);
            }
            throw new RuntimeException($safeError, (int) $e->getCode());
        } finally {
            $lock->release();
        }
    }

    /**
     * Verifica SELECT DATABASE(), CURRENT_USER(), identidad exacta de origen/destino
     * y permisos SQL reales de solo lectura en MySQL/MariaDB (SHOW GRANTS FOR CURRENT_USER()).
     */
    public function verifyConnections(): array
    {
        DatabaseGuard::assertSafeDatabase($this->targetConnName);

        $source = $this->sourceDb();
        DatabaseGuard::attachReadOnlyGuard($source);

        $target = $this->targetDb();

        $sourceInfo = $this->inspectConnectionIdentity($source);
        $targetInfo = $this->inspectConnectionIdentity($target);

        if ($source->getDriverName() !== 'sqlite' && $target->getDriverName() !== 'sqlite') {
            $expectedSourceDb = strtolower(trim((string) config("database.connections.{$this->sourceConnName}.database", '')));
            $expectedTargetDb = strtolower(trim((string) config("database.connections.{$this->targetConnName}.database", '')));

            if ($expectedSourceDb !== '' && strtolower($sourceInfo['database']) !== $expectedSourceDb) {
                throw new RuntimeException(
                    "Identidad de origen inesperada: activa '{$sourceInfo['database']}', esperada '{$expectedSourceDb}'."
                );
            }
            if ($expectedTargetDb !== '' && strtolower($targetInfo['database']) !== $expectedTargetDb) {
                throw new RuntimeException(
                    "Identidad de destino inesperada: activa '{$targetInfo['database']}', esperada '{$expectedTargetDb}'."
                );
            }
            if (strtolower($sourceInfo['database']) === strtolower($targetInfo['database'])) {
                throw new RuntimeException(
                    "Error de seguridad: origen y destino apuntan a la misma base de datos '{$sourceInfo['database']}'."
                );
            }

            // Verificar permisos SQL reales de solo lectura del usuario de origen
            $this->assertSourceUserIsReadOnly($source, $sourceInfo['database']);
        }

        return [
            'source_database' => $sourceInfo['database'],
            'source_user' => $sourceInfo['user'],
            'target_database' => $targetInfo['database'],
            'target_user' => $targetInfo['user'],
        ];
    }

    /**
     * Comprueba mediante SHOW GRANTS FOR CURRENT_USER() que el usuario de production_readonly
     * NO posea privilegios de escritura ni DDL sobre la base de origen.
     */
    public function assertSourceUserIsReadOnly(Connection $source, string $sourceDatabase): void
    {
        $rows = $source->select('SHOW GRANTS FOR CURRENT_USER()');
        $grantLines = [];
        foreach ($rows as $row) {
            foreach ((array) $row as $val) {
                if (is_string($val)) {
                    $grantLines[] = $val;
                }
            }
        }

        self::assertGrantLinesAreReadOnly($grantLines, $sourceDatabase);
    }

    /**
     * Valida líneas de SHOW GRANTS (testeable de forma unitaria sin requerir servidor MySQL productivo).
     *
     * @param array<int, string> $grantLines
     */
    public static function assertGrantLinesAreReadOnly(array $grantLines, string $sourceDatabase): void
    {
        $hasSelect = false;
        $dbPattern = preg_quote($sourceDatabase, '/');

        foreach ($grantLines as $line) {
            $upper = strtoupper($line);
            $appliesToSource = str_contains($upper, ' ON *.* ')
                || preg_match("/ON\s+`?{$dbPattern}`?\./i", $line) === 1;

            if (! $appliesToSource) {
                continue;
            }

            if (preg_match('/\b(ALL\s+PRIVILEGES|INSERT|UPDATE|DELETE|DROP|ALTER|CREATE|TRUNCATE|TRIGGER|SUPER|FILE)\b/i', $upper)) {
                throw new RuntimeException(
                    "El usuario de production_readonly posee privilegios de escritura/DDL no permitidos sobre '{$sourceDatabase}'. Utilice el usuario dedicado de solo lectura (ej. escarperu_ctrl_ro)."
                );
            }

            if (str_contains($upper, 'SELECT')) {
                $hasSelect = true;
            }
        }

        if (! $hasSelect) {
            throw new RuntimeException(
                "El usuario de production_readonly no cuenta con privilegios SELECT verificados sobre '{$sourceDatabase}'."
            );
        }
    }

    /**
     * Sanitiza cualquier excepción para evitar filtrar SQL crudo, DNIs, teléfonos, nombres u observaciones.
     */
    public static function sanitizeTechnicalError(Throwable $e): string
    {
        $class = class_basename($e);
        $code = (string) $e->getCode();

        // Si es QueryException o PDOException, nunca incluir la consulta SQL ni bindings (pueden contener PII)
        if ($e instanceof \Illuminate\Database\QueryException || $e instanceof \PDOException) {
            return "DatabaseError [{$class} SQLSTATE={$code}]: Error SQL durante la operación ETL (detalle sanitizado sin PII).";
        }

        $msg = $e->getMessage();
        // Eliminar literales entre comillas simples/dobles y secuencias numéricas de 6+ dígitos (DNI/teléfonos)
        $msg = preg_replace("/'[^']*'/", "'[REDACTED]'", $msg) ?? $msg;
        $msg = preg_replace('/"[^"]*"/', '"[REDACTED]"', $msg) ?? $msg;
        $msg = preg_replace('/\b\d{6,}\b/', '[NUM]', $msg) ?? $msg;

        return mb_substr("[{$class}] {$msg}", 0, 480);
    }

    /**
     * Normalización oficial compatible con TipificacionNormalizer de Escall-Production:
     * mayúsculas, remoción de tildes/diacríticos, normalización de guiones y espacios.
     */
    public static function normalizeOfficialKey(string $value): string
    {
        $clean = str_replace(["\xEF\xBB\xBF", "\xC2\xA0", "\u{200B}"], ['', ' ', ' '], $value);
        $clean = trim($clean);
        if ($clean === '') {
            return '';
        }

        // Normalizar guiones tipográficos (en-dash, em-dash) a guion ASCII estándar
        $clean = str_replace(["\u{2013}", "\u{2014}", "\u{2212}"], '-', $clean);
        $clean = preg_replace('/\s*-\s*/u', ' - ', $clean) ?? $clean;
        $clean = preg_replace('/\s+/u', ' ', $clean) ?? $clean;

        // Normalizar tildes comunes en español
        $clean = strtr(mb_strtoupper($clean, 'UTF-8'), [
            'Á' => 'A', 'À' => 'A', 'Ä' => 'A', 'Â' => 'A',
            'É' => 'E', 'È' => 'E', 'Ë' => 'E', 'Ê' => 'E',
            'Í' => 'I', 'Ì' => 'I', 'Ï' => 'I', 'Î' => 'I',
            'Ó' => 'O', 'Ò' => 'O', 'Ö' => 'O', 'Ô' => 'O',
            'Ú' => 'U', 'Ù' => 'U', 'Ü' => 'U', 'Û' => 'U',
        ]);

        return trim($clean);
    }

    /**
     * Nombres de campañas técnicas / multicartera del CRM que NUNCA representan
     * una única cartera comercial (idéntico a OperationalReportDataService::isTechnicalCarteraName).
     */
    public static function isTechnicalCarteraName(?string $raw): bool
    {
        if ($raw === null) {
            return true;
        }
        $norm = self::normalizeOfficialKey($raw);
        if ($norm === '') {
            return true;
        }

        return str_starts_with($norm, 'MULTI_')
            || str_starts_with($norm, 'MULTI ')
            || str_starts_with($norm, 'MULTICARTERA')
            || str_starts_with($norm, 'CAMPANA_')
            || str_starts_with($norm, 'CAMPAÑA_')
            || in_array($norm, ['MULTI', 'TODAS', 'GENERAL', 'SIN CARTERA'], true);
    }

    /**
     * Resuelve una cartera comercial explícita desde gestiones_sp.cartera,
     * ignorando campañas técnicas (MULTI*, MULTICARTERA*, etc.) y aceptando variantes compactas.
     */
    protected function resolveExplicitCommercialPortfolioId(?string $rawCartera): ?int
    {
        if (self::isTechnicalCarteraName($rawCartera)) {
            return null;
        }

        $norm = self::normalizeOfficialKey((string) $rawCartera);
        if ($norm === '') {
            return null;
        }

        if (isset($this->portfolioLookup[$norm])) {
            return $this->portfolioLookup[$norm];
        }

        $compact = str_replace(' ', '', $norm);

        return $this->portfolioLookup[$compact] ?? null;
    }

    /**
     * Registra una cartera comercial y su variante compacta (ej. "KP INVEST" <-> "KPINVEST").
     */
    protected function registerPortfolioLookup(string $rawName, int $portfolioId): void
    {
        $norm = self::normalizeOfficialKey($rawName);
        if ($norm === '' || self::isTechnicalCarteraName($norm)) {
            return;
        }
        $this->portfolioLookup[$norm] = $portfolioId;
        $this->portfolioLookup[str_replace(' ', '', $norm)] = $portfolioId;
    }

    protected function inspectConnectionIdentity(Connection $conn): array
    {
        if ($conn->getDriverName() === 'sqlite') {
            return [
                'database' => (string) $conn->getDatabaseName(),
                'user' => 'sqlite_local',
            ];
        }

        $row = $conn->selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS usr');

        return [
            'database' => (string) ($row->db ?? $conn->getDatabaseName()),
            'user' => (string) ($row->usr ?? ''),
        ];
    }

    protected function syncCatalogs(bool $dryRun, array &$stats): void
    {
        $now = Carbon::now('America/Lima')->toDateTimeString();

        $carteras = $this->sourceDb()->table('carteras')->orderBy('id')->get();
        foreach ($carteras as $c) {
            $name = trim((string) $c->nombre);
            if ($name === '') {
                continue;
            }
            $code = $this->normalizeCode($name, 'CARTERA_'.$c->id);
            $existing = $this->targetDb()->table('portfolios')
                ->where('code', $code)
                ->orWhereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                ->first();

            if ($existing) {
                $portfolioId = (int) $existing->id;
                if (! $dryRun) {
                    $this->targetDb()->table('portfolios')->where('id', $portfolioId)->update([
                        'name' => $name,
                        'active' => (bool) $c->activo,
                        'updated_at' => $now,
                    ]);
                }
            } elseif ($dryRun) {
                $portfolioId = -1 * (int) $c->id;
            } else {
                $portfolioId = (int) $this->targetDb()->table('portfolios')->insertGetId([
                    'code' => $code,
                    'name' => $name,
                    'description' => 'Cartera importada desde Escall-Production',
                    'active' => (bool) $c->activo,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $this->carteraMap[(int) $c->id] = $portfolioId;
            $this->registerPortfolioLookup($name, $portfolioId);
            $this->registerPortfolioLookup($code, $portfolioId);
            $stats['catalogs']['portfolios']++;
        }

        if (Schema::connection($this->sourceConnName)->hasTable('cartera_aliases')) {
            $aliases = $this->sourceDb()->table('cartera_aliases')->orderBy('id')->get();
            foreach ($aliases as $a) {
                $aliasRaw = trim((string) $a->origen_cartera);
                $portfolioId = $this->carteraMap[(int) $a->cartera_id] ?? null;
                if ($aliasRaw === '' || $portfolioId === null) {
                    continue;
                }
                if (! $dryRun && $portfolioId > 0) {
                    $exists = $this->targetDb()->table('portfolio_aliases')
                        ->where('portfolio_id', $portfolioId)
                        ->where('alias_raw', $aliasRaw)
                        ->exists();
                    if (! $exists) {
                        $this->targetDb()->table('portfolio_aliases')->insert([
                            'portfolio_id' => $portfolioId,
                            'alias_raw' => $aliasRaw,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                }
                $this->registerPortfolioLookup($aliasRaw, $portfolioId);
                $stats['catalogs']['portfolio_aliases']++;
            }
        }

        foreach ($this->targetDb()->table('portfolios')->get() as $p) {
            $this->registerPortfolioLookup((string) $p->name, (int) $p->id);
            $this->registerPortfolioLookup((string) $p->code, (int) $p->id);
        }
        foreach ($this->targetDb()->table('portfolio_aliases')->get() as $pa) {
            $this->registerPortfolioLookup((string) $pa->alias_raw, (int) $pa->portfolio_id);
        }

        if (Schema::connection($this->sourceConnName)->hasTable('asignacion_versiones')) {
            $versions = $this->sourceDb()->table('asignacion_versiones')->orderBy('id')->get();
            foreach ($versions as $v) {
                $date = Carbon::parse((string) $v->periodo);
                $code = $date->format('Ym');
                $periodName = ucfirst($date->locale('es')->translatedFormat('F Y'));
                $isActive = (bool) $v->is_active;

                $existing = $this->targetDb()->table('assignment_periods')->where('code', $code)->first();
                if ($existing) {
                    $periodId = (int) $existing->id;
                    if (! $dryRun && $isActive && ! $existing->is_active) {
                        $this->targetDb()->table('assignment_periods')->where('id', $periodId)->update([
                            'is_active' => true,
                            'updated_at' => $now,
                        ]);
                    }
                } elseif ($dryRun) {
                    $periodId = -1 * (int) $v->id;
                } else {
                    $periodId = (int) $this->targetDb()->table('assignment_periods')->insertGetId([
                        'code' => $code,
                        'name' => $periodName,
                        'start_date' => $date->copy()->startOfMonth()->toDateString(),
                        'end_date' => $date->copy()->endOfMonth()->toDateString(),
                        'is_active' => $isActive,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                $this->versionMap[(int) $v->id] = [
                    'period_id' => $periodId,
                    'is_active' => $isActive,
                    'periodo' => $date->toDateString(),
                ];
                $stats['catalogs']['periods']++;
            }
        }

        $this->syncTipificaciones($dryRun, $stats, $now);
    }

    protected function syncTipificaciones(bool $dryRun, array &$stats, string $now): void
    {
        $groupMap = [];
        foreach ($this->targetDb()->table('contact_groups')->get() as $g) {
            $groupMap[strtoupper((string) $g->code)] = (int) $g->id;
        }
        $defaultGroups = [
            'CD' => ['name' => 'CONTACTO DIRECTO', 'order' => 1],
            'CI' => ['name' => 'CONTACTO INDIRECTO', 'order' => 2],
            'IL' => ['name' => 'ILOCALIZADO', 'order' => 3],
            'NC' => ['name' => 'NO CONTACTO', 'order' => 4],
        ];
        foreach ($defaultGroups as $gCode => $meta) {
            if (! isset($groupMap[$gCode]) && ! $dryRun) {
                $groupMap[$gCode] = (int) $this->targetDb()->table('contact_groups')->insertGetId([
                    'code' => $gCode,
                    'name' => $meta['name'],
                    'display_order' => $meta['order'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        $crById = [];
        foreach ($this->targetDb()->table('contact_results')->get() as $cr) {
            $entry = ['id' => (int) $cr->id, 'generates_promise' => (bool) $cr->generates_promise];
            $crById[(int) $cr->id] = $entry;
            $this->tipificacionLookup[self::normalizeOfficialKey((string) $cr->code)] = $entry;
            $this->tipificacionLookup[self::normalizeOfficialKey((string) $cr->name)] = $entry;
        }
        foreach ($this->targetDb()->table('contact_result_aliases')->get() as $cra) {
            if (isset($crById[(int) $cra->contact_result_id])) {
                $this->tipificacionLookup[self::normalizeOfficialKey((string) $cra->alias_raw)] = $crById[(int) $cra->contact_result_id];
            }
        }

        // Registrar las 17 tipificaciones oficiales de Escall-Production (PALETA) y sus 19 equivalencias (ALIAS)
        $paletaEntries = [];
        foreach (self::OFFICIAL_PALETA as $pCode => $pMeta) {
            [$weight, $pDesc, $pGroupCode, $pPromise] = $pMeta;
            $groupId = $groupMap[$pGroupCode] ?? ($groupMap['NC'] ?? array_values($groupMap)[0] ?? null);
            $existing = $this->targetDb()->table('contact_results')
                ->where('code', $pCode)
                ->first();

            if ($existing) {
                $rid = (int) $existing->id;
                $pPromise = $pPromise || (bool) $existing->generates_promise;
            } elseif ($dryRun || $groupId === null) {
                $rid = -1000 - $weight;
            } else {
                // Evitar colisión en columna unique(name) si ya existe una descripción igual con otro código
                $nameToInsert = $this->targetDb()->table('contact_results')->where('name', $pDesc)->exists()
                    ? "{$pCode} - {$pDesc}"
                    : $pDesc;
                $rid = (int) $this->targetDb()->table('contact_results')->insertGetId([
                    'contact_group_id' => $groupId,
                    'code' => $pCode,
                    'name' => $nameToInsert,
                    'is_effective_contact' => $pGroupCode === 'CD',
                    'generates_promise' => $pPromise,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $entry = ['id' => $rid, 'generates_promise' => $pPromise];
            $paletaEntries[$pCode] = $entry;
            $this->tipificacionLookup[self::normalizeOfficialKey($pCode)] = $entry;
            $this->tipificacionLookup[self::normalizeOfficialKey("{$pCode} - {$pDesc}")] = $entry;
            if (! isset($this->tipificacionLookup[self::normalizeOfficialKey($pDesc)])) {
                $this->tipificacionLookup[self::normalizeOfficialKey($pDesc)] = $entry;
            }
        }

        foreach (self::OFFICIAL_ALIASES as $aliasText => $targetCode) {
            if (! isset($paletaEntries[$targetCode])) {
                continue;
            }
            $entry = $paletaEntries[$targetCode];
            $this->tipificacionLookup[self::normalizeOfficialKey($aliasText)] = $entry;
            if (! $dryRun && $entry['id'] > 0) {
                $exists = $this->targetDb()->table('contact_result_aliases')
                    ->where('contact_result_id', $entry['id'])
                    ->where('alias_raw', $aliasText)
                    ->exists();
                if (! $exists) {
                    $this->targetDb()->table('contact_result_aliases')->insert([
                        'contact_result_id' => $entry['id'],
                        'alias_raw' => $aliasText,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        }

        if (! Schema::connection($this->sourceConnName)->hasTable('tipificaciones')) {
            return;
        }

        $sourceTipIdToTarget = [];
        $tips = $this->sourceDb()->table('tipificaciones')->where('activo', 1)->orderBy('peso')->get();
        foreach ($tips as $t) {
            $code = strtoupper(trim((string) $t->codigo));
            $desc = trim((string) $t->descripcion);
            $tipo = self::normalizeOfficialKey((string) $t->tipo_contacto);

            $groupCode = str_contains($tipo, 'NO EFECTIVO') || str_contains($tipo, 'INDIRECTO')
                ? 'CI'
                : (str_contains($tipo, 'EFECTIVO') || str_contains($tipo, 'DIRECTO') ? 'CD' : 'NC');
            $groupId = $groupMap[$groupCode] ?? ($groupMap['NC'] ?? array_values($groupMap)[0] ?? null);

            $descNorm = self::normalizeOfficialKey($desc);
            $generatesPromise = in_array($code, ['PDP', 'PP', 'CP', 'COMPROMISO'], true)
                || str_contains($descNorm, 'PROMESA')
                || str_contains($descNorm, 'COMPROMISO');
            $isEffective = $groupCode === 'CD';

            $existing = $this->targetDb()->table('contact_results')
                ->where('code', $code)
                ->orWhereRaw('LOWER(name) = ?', [mb_strtolower($desc)])
                ->first();

            if ($existing) {
                $resultId = (int) $existing->id;
                $generatesPromise = $generatesPromise || (bool) $existing->generates_promise;
            } elseif ($dryRun || $groupId === null) {
                $resultId = -1 * (int) $t->id;
            } else {
                $resultId = (int) $this->targetDb()->table('contact_results')->insertGetId([
                    'contact_group_id' => $groupId,
                    'code' => $code,
                    'name' => $desc,
                    'is_effective_contact' => $isEffective,
                    'generates_promise' => $generatesPromise,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $entry = ['id' => $resultId, 'generates_promise' => $generatesPromise];
            $sourceTipIdToTarget[(int) $t->id] = $entry;
            $this->tipificacionLookup[self::normalizeOfficialKey($code)] = $entry;
            $this->tipificacionLookup[$descNorm] = $entry;
            $this->tipificacionLookup[self::normalizeOfficialKey("{$code} - {$desc}")] = $entry;
            $stats['catalogs']['contact_results']++;
        }

        if (Schema::connection($this->sourceConnName)->hasTable('tipificaciones_homologaciones')) {
            $homologs = $this->sourceDb()->table('tipificaciones_homologaciones')->where('activo', 1)->get();
            foreach ($homologs as $h) {
                $targetEntry = $sourceTipIdToTarget[(int) $h->tipificacion_id] ?? null;
                if (! $targetEntry) {
                    continue;
                }
                foreach (array_unique(array_filter([trim((string) $h->tipificacion_original), trim((string) $h->tipificacion_normalizada)])) as $alias) {
                    $this->tipificacionLookup[self::normalizeOfficialKey($alias)] = $targetEntry;
                    if (! $dryRun && $targetEntry['id'] > 0) {
                        $exists = $this->targetDb()->table('contact_result_aliases')
                            ->where('contact_result_id', $targetEntry['id'])
                            ->where('alias_raw', $alias)
                            ->exists();
                        if (! $exists) {
                            $this->targetDb()->table('contact_result_aliases')->insert([
                                'contact_result_id' => $targetEntry['id'],
                                'alias_raw' => $alias,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ]);
                        }
                    }
                    $stats['catalogs']['contact_result_aliases']++;
                }
            }
        }
    }

    protected function loadAdvisorLookup(): void
    {
        $this->advisorLookup = [];
        foreach ($this->targetDb()->table('advisors')->get() as $adv) {
            $this->advisorLookup[self::normalizeOfficialKey((string) $adv->code)] = (int) $adv->id;
            $this->advisorLookup[self::normalizeOfficialKey((string) $adv->name)] = (int) $adv->id;
        }
    }

    protected function importAssignmentsAndClients(
        int $batchSize,
        bool $dryRun,
        ?int $limit,
        ?int $fromId,
        bool $resetCursor,
        ?int $runId,
        array &$stats
    ): void {
        $cursorKey = 'asignaciones';
        $maxSourceId = (int) ($this->sourceDb()->table('asignaciones')->max('id') ?? 0);
        $stats['bounds'][$cursorKey] = $maxSourceId;

        // Si se usa --from-id para reprocesar un rango puntual, NO avanzar el cursor global
        $canAdvanceGlobalCursor = $fromId === null;
        $stats['cursor_advanced'][$cursorKey] = false;

        $lastId = $fromId !== null ? max(0, $fromId - 1) : ($resetCursor ? 0 : $this->getCursorLastId($cursorKey));
        $processed = 0;

        while ($lastId < $maxSourceId) {
            $take = $limit !== null ? min($batchSize, max(0, $limit - $processed)) : $batchSize;
            if ($take <= 0) {
                break;
            }

            $rows = $this->sourceDb()
                ->table('asignaciones')
                ->where('id', '>', $lastId)
                ->where('id', '<=', $maxSourceId)
                ->orderBy('id')
                ->limit($take)
                ->get();

            if ($rows->isEmpty()) {
                break;
            }

            // Precarga por lotes de clientes existentes para evitar N+1 (optimizado para >126k filas)
            $docsInBatch = $rows->pluck('documento')
                ->map(fn ($d) => trim((string) ($d ?? '')))
                ->filter()
                ->unique()
                ->values()
                ->all();

            $existingClientsByKey = [];
            if (! empty($docsInBatch)) {
                foreach ($this->targetDb()->table('clients')->whereIn('document_number', $docsInBatch)->get() as $cl) {
                    $existingClientsByKey["{$cl->document_type}|{$cl->document_number}"] = $cl;
                }
            }

            $batchRejections = [];
            $now = Carbon::now('America/Lima')->toDateTimeString();

            $processor = function () use ($rows, &$existingClientsByKey, $dryRun, $now, &$stats, &$batchRejections, &$lastId, &$processed): void {
                foreach ($rows as $row) {
                    $lastId = (int) $row->id;
                    $processed++;
                    $stats['read']++;

                    $doc = trim((string) ($row->documento ?? ''));
                    $codigo = trim((string) ($row->codigo ?? ''));
                    $portfolioId = $this->carteraMap[(int) $row->cartera_id] ?? null;
                    $versionMeta = $this->versionMap[(int) $row->version_id] ?? null;

                    if ($doc === '' || $codigo === '') {
                        $this->pushRejection($batchRejections, $stats, 'asignacion', (string) $row->id, 'MISSING_IDENTIFIER', 'Documento o codigo vacio en origen.');
                        continue;
                    }

                    // Nunca truncar identificadores críticos: rechazar si exceden el esquema (64 / 150)
                    if (mb_strlen($doc, 'UTF-8') > 64 || mb_strlen($codigo, 'UTF-8') > 150) {
                        $this->pushRejection($batchRejections, $stats, 'asignacion', (string) $row->id, 'IDENTIFIER_TOO_LONG', 'Documento (>64) o codigo (>150) excede el limite del esquema.');
                        continue;
                    }

                    if ($portfolioId === null || $versionMeta === null) {
                        $this->pushRejection($batchRejections, $stats, 'asignacion', (string) $row->id, 'INVALID_RELATION', 'Cartera o version de asignacion no encontrada.');
                        continue;
                    }

                    $docType = strlen($doc) === 11 ? 'RUC' : (strlen($doc) === 8 ? 'DNI' : 'DOC');
                    $clientKey = "{$docType}|{$doc}";
                    $fullName = trim((string) ($row->nombre_cliente ?? '')) ?: 'TITULAR SIN NOMBRE';
                    // Preservar precisión DECIMAL(20,6) del origen
                    $capital = number_format((float) ($row->deuda_capital ?? 0), 6, '.', '');
                    $totalDebt = number_format((float) ($row->deuda_total ?? 0), 6, '.', '');
                    $paymentStatus = trim((string) ($row->estado_pago ?? '')) ?: null;
                    $entityNameRaw = $row->entidad ? mb_substr(trim((string) $row->entidad), 0, 255) : null;
                    $isActiveVersion = (bool) $versionMeta['is_active'];

                    if ($dryRun) {
                        if (isset($existingClientsByKey[$clientKey])) {
                            $stats['updated']++;
                        } else {
                            $stats['inserted']++;
                        }
                        continue;
                    }

                    $existingClient = $existingClientsByKey[$clientKey] ?? null;

                    $clientPayload = [
                        'full_name' => mb_substr($fullName, 0, 200),
                        'address' => $row->direccion ? mb_substr(trim((string) $row->direccion), 0, 255) : ($existingClient->address ?? null),
                        'department' => $row->departamento ? mb_substr(trim((string) $row->departamento), 0, 100) : ($existingClient->department ?? null),
                        'is_demo' => false,
                        'updated_at' => $now,
                    ];
                    if ($this->hasClientProvinceCol) {
                        $clientPayload['province'] = $row->provincia ? mb_substr(trim((string) $row->provincia), 0, 100) : ($existingClient->province ?? null);
                    }
                    if ($this->hasClientDistrictCol) {
                        $clientPayload['district'] = $row->distrito ? mb_substr(trim((string) $row->distrito), 0, 100) : ($existingClient->district ?? null);
                    }

                    if ($existingClient) {
                        $clientId = (int) $existingClient->id;
                        $this->targetDb()->table('clients')->where('id', $clientId)->update($clientPayload);
                    } else {
                        $clientId = (int) $this->targetDb()->table('clients')->insertGetId(array_merge($clientPayload, [
                            'document_type' => $docType,
                            'document_number' => $doc,
                            'created_at' => $now,
                        ]));
                        $existingClientsByKey[$clientKey] = (object) array_merge($clientPayload, [
                            'id' => $clientId,
                            'document_type' => $docType,
                            'document_number' => $doc,
                        ]);
                    }

                    // Upsert ClientAccount sin truncar codigo (VARCHAR 150) y protegiendo cuentas activas frente a históricas
                    $existingAccount = $this->targetDb()->table('client_accounts')
                        ->where('client_id', $clientId)
                        ->where('portfolio_id', $portfolioId)
                        ->where('account_number', $codigo)
                        ->first();

                    $accountStatus = $isActiveVersion ? 'activa' : 'historica';
                    if ($existingAccount) {
                        $accountId = (int) $existingAccount->id;
                        if ($isActiveVersion || $existingAccount->status !== 'activa') {
                            $this->targetDb()->table('client_accounts')->where('id', $accountId)->update([
                                'capital_amount' => $capital,
                                'total_debt' => $totalDebt,
                                'payment_status' => $paymentStatus,
                                'entity_name_raw' => $entityNameRaw ?? $existingAccount->entity_name_raw,
                                'status' => $accountStatus,
                                'is_demo' => false,
                                'updated_at' => $now,
                            ]);
                        }
                        $stats['updated']++;
                    } else {
                        $accountId = (int) $this->targetDb()->table('client_accounts')->insertGetId([
                            'client_id' => $clientId,
                            'portfolio_id' => $portfolioId,
                            'entity_name_raw' => $entityNameRaw,
                            'account_number' => $codigo,
                            'capital_amount' => $capital,
                            'interest_amount' => '0.000000',
                            'total_debt' => $totalDebt,
                            'accumulated_payment' => '0.000000',
                            'currency' => 'PEN',
                            'status' => $accountStatus,
                            'payment_status' => $paymentStatus,
                            'is_demo' => false,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                        $stats['inserted']++;
                    }

                    // Upsert Assignment: nunca degradar una asignación 'vigente' a 'historica'
                    $periodId = $versionMeta['period_id'];
                    $existingAssignment = $this->targetDb()->table('assignments')
                        ->where('client_account_id', $accountId)
                        ->where('assignment_period_id', $periodId)
                        ->first();

                    $assignmentStatus = $isActiveVersion ? 'vigente' : 'historica';
                    if ($existingAssignment) {
                        if ($isActiveVersion && $existingAssignment->status !== 'vigente') {
                            $this->targetDb()->table('assignments')->where('id', $existingAssignment->id)->update([
                                'status' => 'vigente',
                                'updated_at' => $now,
                            ]);
                        }
                    } else {
                        $this->targetDb()->table('assignments')->insert([
                            'client_account_id' => $accountId,
                            'assignment_period_id' => $periodId,
                            'advisor_id' => null,
                            'assigned_at' => $versionMeta['periodo'].' 00:00:00',
                            'status' => $assignmentStatus,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                }
            };

            if ($dryRun) {
                $processor();
            } else {
                $this->targetDb()->transaction(function () use ($processor, &$batchRejections, $runId, $cursorKey, &$lastId, $rows, $canAdvanceGlobalCursor, &$stats): void {
                    $processor();
                    $this->flushRejections($runId, $batchRejections);
                    if ($canAdvanceGlobalCursor) {
                        $this->saveCursor($cursorKey, $lastId, $runId, $rows->count());
                        $stats['cursor_advanced'][$cursorKey] = true;
                    }
                });
            }

            gc_collect_cycles();
        }
    }

    protected function importInteractionsAndPromises(
        int $batchSize,
        bool $dryRun,
        ?string $from,
        ?string $to,
        ?int $limit,
        ?int $fromId,
        bool $resetCursor,
        ?int $runId,
        array &$stats
    ): void {
        $cursorKey = 'gestiones_sp';
        $maxSourceId = (int) ($this->sourceDb()->table('gestiones_sp')->max('id') ?? 0);
        $stats['bounds'][$cursorKey] = $maxSourceId;

        // Filtros por fecha (--from/--to) o --from-id NO deben avanzar el cursor global
        $isDateFiltered = $from !== null || $to !== null;
        $canAdvanceGlobalCursor = ! $isDateFiltered && $fromId === null;
        $stats['cursor_advanced'][$cursorKey] = false;
        $stats['historical_clients_created'] = 0;

        // Cargar únicamente la lista pequeña de meses históricos con asignaciones activas (cero carga masiva en RAM)
        $allHistoricalMonths = [];
        $latestActivePeriod = '';
        if (Schema::connection($this->sourceConnName)->hasTable('asignacion_versiones')) {
            $activePeriods = $this->sourceDb()
                ->table('asignacion_versiones')
                ->where('is_active', 1)
                ->select('periodo')
                ->distinct()
                ->orderBy('periodo')
                ->pluck('periodo');

            foreach ($activePeriods as $per) {
                $monthStr = substr((string) $per, 0, 7).'-01';
                $allHistoricalMonths[$monthStr] = true;
                if ($monthStr > $latestActivePeriod) {
                    $latestActivePeriod = $monthStr;
                }
            }
        }

        $lastId = $fromId !== null
            ? max(0, $fromId - 1)
            : (($resetCursor || $isDateFiltered) ? 0 : $this->getCursorLastId($cursorKey));
        $processed = 0;

        while ($lastId < $maxSourceId) {
            $take = $limit !== null ? min($batchSize, max(0, $limit - $processed)) : $batchSize;
            if ($take <= 0) {
                break;
            }

            $q = $this->sourceDb()
                ->table('gestiones_sp')
                ->where('id', '>', $lastId)
                ->where('id', '<=', $maxSourceId)
                ->orderBy('id')
                ->limit($take);

            if ($from !== null) {
                $q->where('fecha_gestion', '>=', $from);
            }
            if ($to !== null) {
                $q->where('fecha_gestion', '<=', $to);
            }

            $rows = $q->get();
            if ($rows->isEmpty()) {
                break;
            }

            // Precarga en bloque por lote (optimizado para ~142,822 gestiones sin cargar histórico global en memoria)
            $docs = $rows->pluck('documento')
                ->map(fn ($d) => trim((string) ($d ?? '')))
                ->filter()
                ->unique()
                ->values()
                ->all();

            $clientIdByDoc = empty($docs)
                ? []
                : $this->targetDb()->table('clients')
                    ->whereIn('document_number', $docs)
                    ->pluck('id', 'document_number')
                    ->map(fn ($id) => (int) $id)
                    ->all();

            // Consulta indexada por lote de pertenencia comercial (documento -> cartera_id y periodo) en Escall-Production
            /** @var array<string, array<int, bool>> $docAllPortfolios */
            $docAllPortfolios = [];
            /** @var array<string, array<string, array<int, bool>>> $docMonthPortfolios */
            $docMonthPortfolios = [];

            if (! empty($docs) && Schema::connection($this->sourceConnName)->hasTable('asignaciones')) {
                $asigHistory = $this->sourceDb()
                    ->table('asignaciones as a')
                    ->join('asignacion_versiones as v', 'v.id', '=', 'a.version_id')
                    ->where('v.is_active', 1)
                    ->whereIn('a.documento', $docs)
                    ->select(['a.documento', 'a.periodo', 'a.cartera_id'])
                    ->distinct()
                    ->get();

                foreach ($asigHistory as $ah) {
                    $d = trim((string) $ah->documento);
                    $pid = $this->carteraMap[(int) $ah->cartera_id] ?? null;
                    if ($d === '' || $pid === null) {
                        continue;
                    }
                    $month = substr((string) $ah->periodo, 0, 7).'-01';
                    $docAllPortfolios[$d][$pid] = true;
                    $docMonthPortfolios[$d][$month][$pid] = true;
                }
            }

            $fingerprints = $rows->map(fn ($r) => hash('sha256', "escarperu_production:gestiones_sp:{$r->id}"))->all();
            $existingByFp = $this->targetDb()->table('interactions')
                ->whereIn('source_fingerprint', $fingerprints)
                ->pluck('id', 'source_fingerprint')
                ->map(fn ($id) => (int) $id)
                ->all();

            $batchRejections = [];
            $now = Carbon::now('America/Lima')->toDateTimeString();

            $processor = function () use (
                $rows,
                &$clientIdByDoc,
                $docAllPortfolios,
                $docMonthPortfolios,
                $allHistoricalMonths,
                $latestActivePeriod,
                $existingByFp,
                $dryRun,
                $now,
                &$stats,
                &$batchRejections,
                &$lastId,
                &$processed
            ): void {
                foreach ($rows as $row) {
                    $lastId = (int) $row->id;
                    $processed++;
                    $stats['read']++;

                    $doc = trim((string) ($row->documento ?? ''));
                    $phone = trim((string) ($row->telefono ?? '')) ?: null;
                    $carteraRaw = trim((string) ($row->cartera ?? ''));
                    $tipRaw = trim((string) ($row->tipificacion ?? ''));

                    if ($doc === '' || empty($row->fecha_gestion)) {
                        $this->pushRejection($batchRejections, $stats, 'gestion', (string) $row->id, 'MISSING_REQUIRED_FIELDS', 'Documento o fecha_gestion ausente.');
                        continue;
                    }

                    if (mb_strlen($doc, 'UTF-8') > 64 || ($phone !== null && mb_strlen($phone, 'UTF-8') > 64)) {
                        $this->pushRejection($batchRejections, $stats, 'gestion', (string) $row->id, 'IDENTIFIER_TOO_LONG', 'Documento o telefono excede 64 caracteres.');
                        continue;
                    }

                    // Resolución de cartera comercial siguiendo estrictamente OperationalReportDataService + CarteraResolver
                    $eventMonth = substr((string) $row->fecha_gestion, 0, 7).'-01';
                    $explicitPid = $this->resolveExplicitCommercialPortfolioId($carteraRaw);
                    $docPortfolios = $docAllPortfolios[$doc] ?? [];
                    $portfolioId = null;

                    if ($explicitPid !== null) {
                        // Nunca mezclar KP INVEST, TEC CENTER y EXPERTIS: si el documento es exclusivo de otra cartera, rechazar
                        if (count($docPortfolios) === 1 && ! isset($docPortfolios[$explicitPid])) {
                            $this->pushRejection($batchRejections, $stats, 'gestion', (string) $row->id, 'CONTRADICTORY_PORTFOLIO', 'Cartera explicita contradice la cartera comercial exclusiva del documento.');
                            continue;
                        }
                        $portfolioId = $explicitPid;
                    } elseif (! self::isTechnicalCarteraName($carteraRaw)) {
                        // Cartera no técnica desconocida (sin alias registrado)
                        $this->pushRejection($batchRejections, $stats, 'gestion', (string) $row->id, 'UNMAPPED_PORTFOLIO', 'Cartera de origen sin mapeo valido.');
                        continue;
                    } elseif (count($docPortfolios) === 1) {
                        // Campaña técnica (MULTI/MULTICARTERA) en documento inequívocamente exclusivo de una cartera comercial
                        $portfolioId = (int) array_key_first($docPortfolios);
                    } elseif (count($docPortfolios) > 1) {
                        // Documento compartido entre múltiples carteras: resolver por mes histórico exacto (sin mezcla arbitraria)
                        $ownersInMonth = $docMonthPortfolios[$doc][$eventMonth] ?? [];
                        if (count($ownersInMonth) === 1) {
                            $portfolioId = (int) array_key_first($ownersInMonth);
                        } elseif (count($ownersInMonth) > 1) {
                            $this->pushRejection($batchRejections, $stats, 'gestion', (string) $row->id, 'AMBIGUOUS_SHARED_PORTFOLIO', 'Documento compartido por multiples carteras en el mismo mes con campana tecnica.');
                            continue;
                        } elseif (isset($allHistoricalMonths[$eventMonth])) {
                            $this->pushRejection($batchRejections, $stats, 'gestion', (string) $row->id, 'AMBIGUOUS_HISTORICAL_MONTH', 'Mes historico con asignaciones activas sin pertenencia univoca del documento.');
                            continue;
                        } else {
                            $latestOwners = $latestActivePeriod !== '' ? ($docMonthPortfolios[$doc][$latestActivePeriod] ?? []) : [];
                            if (count($latestOwners) === 1) {
                                $portfolioId = (int) array_key_first($latestOwners);
                            } else {
                                $this->pushRejection($batchRejections, $stats, 'gestion', (string) $row->id, 'AMBIGUOUS_SHARED_PORTFOLIO', 'Documento compartido sin cartera univoca determinable.');
                                continue;
                            }
                        }
                    } else {
                        // Documento sin asignaciones y con campaña técnica / sin cartera explícita
                        $this->pushRejection($batchRejections, $stats, 'gestion', (string) $row->id, 'UNMAPPED_PORTFOLIO_NO_ASSIGNMENT', 'Campana tecnica sin cartera explicita ni asignacion para el documento.');
                        continue;
                    }

                    $tipResolved = $this->tipificacionLookup[self::normalizeOfficialKey($tipRaw)] ?? null;
                    if ($tipResolved === null) {
                        $this->pushRejection($batchRejections, $stats, 'gestion', (string) $row->id, 'UNMAPPED_TIPIFICACION', 'Tipificacion de origen no homologable.');
                        continue;
                    }

                    $fingerprint = hash('sha256', "escarperu_production:gestiones_sp:{$row->id}");
                    $clientId = $clientIdByDoc[$doc] ?? null;

                    // Cliente histórico (solo existe en gestiones_sp con identidad respaldada por origen):
                    // incorporar en clients SIN inventar cuentas, saldos ni asignaciones.
                    if ($clientId === null && ! $dryRun) {
                        $docType = strlen($doc) === 11 ? 'RUC' : (strlen($doc) === 8 ? 'DNI' : 'DOC');
                        $histName = trim((string) ($row->nombre ?? '')) ?: 'TITULAR HISTORICO';
                        $existingHist = $this->targetDb()->table('clients')
                            ->where('document_type', $docType)
                            ->where('document_number', $doc)
                            ->first();
                        if ($existingHist) {
                            $clientId = (int) $existingHist->id;
                        } else {
                            $clientId = (int) $this->targetDb()->table('clients')->insertGetId([
                                'document_type' => $docType,
                                'document_number' => $doc,
                                'full_name' => mb_substr($histName, 0, 200),
                                'phone' => $phone,
                                'is_demo' => false,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ]);
                            $stats['historical_clients_created']++;
                        }
                        $clientIdByDoc[$doc] = $clientId;
                    }

                    $advisorId = $this->resolveAdvisorFromExtraFields($row->extra_fields ?? null);

                    $commitmentDate = ! empty($row->fecha_pago) ? Carbon::parse((string) $row->fecha_pago)->toDateString() : null;
                    $commitmentAmount = $row->monto_pago !== null && (float) $row->monto_pago > 0
                        ? number_format((float) $row->monto_pago, 6, '.', '')
                        : null;

                    if ($dryRun) {
                        if (isset($existingByFp[$fingerprint])) {
                            $stats['skipped']++;
                        } else {
                            $stats['inserted']++;
                        }
                        $officialCodeForPromise = OfficialTypificationCatalog::resolveCode($tipRaw);
                    if (
                        ($tipResolved['generates_promise'] || OfficialTypificationCatalog::isBackedPromise($officialCodeForPromise, $tipRaw))
                        && $commitmentDate !== null
                        && $commitmentAmount !== null
                    ) {
                            $stats['promises_upserted']++;
                        }
                        continue;
                    }

                    if ($clientId !== null && $phone !== null) {
                        $this->targetDb()->table('clients')
                            ->where('id', $clientId)
                            ->whereNull('phone')
                            ->update(['phone' => $phone, 'updated_at' => $now]);
                    }

                    $payload = [
                        'managed_at' => (string) $row->fecha_gestion,
                        'client_id' => $clientId,
                        'advisor_id' => $advisorId,
                        'portfolio_id' => $portfolioId,
                        'contact_result_id' => $tipResolved['id'],
                        'document_number' => $doc,
                        'phone' => $phone,
                        'channel' => 'call',
                        'observation' => $row->observacion ?? null,
                        'contact_type_raw' => $row->status ? mb_substr(trim((string) $row->status), 0, 100) : null,
                        'result_type_raw' => $tipRaw !== '' ? mb_substr($tipRaw, 0, 150) : null,
                        'commitment_date_raw' => $commitmentDate,
                        'commitment_amount_raw' => $commitmentAmount,
                        'portfolio_code_raw' => $carteraRaw !== '' ? mb_substr($carteraRaw, 0, 100) : null,
                        'source_system' => 'escarperu_production.gestiones_sp',
                        'is_valid' => true,
                        'is_demo' => false,
                        'updated_at' => $now,
                    ];

                    if (isset($existingByFp[$fingerprint])) {
                        $interactionId = $existingByFp[$fingerprint];
                        $this->targetDb()->table('interactions')->where('id', $interactionId)->update($payload);
                        $stats['updated']++;
                    } else {
                        $interactionId = (int) $this->targetDb()->table('interactions')->insertGetId(array_merge($payload, [
                            'source_fingerprint' => $fingerprint,
                            'created_at' => $now,
                        ]));
                        $stats['inserted']++;
                    }

                    $officialCodeForPromise = OfficialTypificationCatalog::resolveCode($tipRaw);
                    if (
                        ($tipResolved['generates_promise'] || OfficialTypificationCatalog::isBackedPromise($officialCodeForPromise, $tipRaw))
                        && $commitmentDate !== null
                        && $commitmentAmount !== null
                    ) {
                        $existingPromise = $this->targetDb()->table('payment_promises')
                            ->where('interaction_id', $interactionId)
                            ->first();

                        $promisePayload = [
                            'client_id' => $clientId,
                            'advisor_id' => $advisorId,
                            'portfolio_id' => $portfolioId,
                            'promise_date' => $commitmentDate,
                            'amount' => $commitmentAmount,
                            'notes' => 'Compromiso importado desde Escall-Production (no constituye pago efectivo).',
                            'updated_at' => $now,
                        ];

                        if ($existingPromise) {
                            $this->targetDb()->table('payment_promises')->where('id', $existingPromise->id)->update($promisePayload);
                        } else {
                            $this->targetDb()->table('payment_promises')->insert(array_merge($promisePayload, [
                                'interaction_id' => $interactionId,
                                'status' => 'pendiente',
                                'created_at' => $now,
                            ]));
                        }
                        $stats['promises_upserted']++;
                    }
                }
            };

            if ($dryRun) {
                $processor();
            } else {
                $this->targetDb()->transaction(function () use ($processor, &$batchRejections, $runId, $cursorKey, &$lastId, $rows, $canAdvanceGlobalCursor, &$stats): void {
                    $processor();
                    $this->flushRejections($runId, $batchRejections);
                    if ($canAdvanceGlobalCursor) {
                        $this->saveCursor($cursorKey, $lastId, $runId, $rows->count());
                        $stats['cursor_advanced'][$cursorKey] = true;
                    }
                });
            }

            gc_collect_cycles();
        }
    }

    protected function computeParitySummary(): array
    {
        $sourceActiveVersionIds = Schema::connection($this->sourceConnName)->hasTable('asignacion_versiones')
            ? $this->sourceDb()->table('asignacion_versiones')->where('is_active', 1)->pluck('id')->all()
            : [];

        $sourceActiveAgg = empty($sourceActiveVersionIds)
            ? (object) ['cnt' => 0, 'cap' => 0, 'tot' => 0]
            : $this->sourceDb()->table('asignaciones')
                ->whereIn('version_id', $sourceActiveVersionIds)
                ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(deuda_capital), 0) as cap, COALESCE(SUM(deuda_total), 0) as tot')
                ->first();

        $targetActiveAgg = $this->targetDb()->table('client_accounts')
            ->where('is_demo', false)
            ->where('status', 'activa')
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(capital_amount), 0) as cap, COALESCE(SUM(total_debt), 0) as tot')
            ->first();

        return [
            'source_active_accounts' => (int) ($sourceActiveAgg->cnt ?? 0),
            'target_active_accounts' => (int) ($targetActiveAgg->cnt ?? 0),
            'source_active_capital' => round((float) ($sourceActiveAgg->cap ?? 0), 6),
            'target_active_capital' => round((float) ($targetActiveAgg->cap ?? 0), 6),
            'source_active_total_debt' => round((float) ($sourceActiveAgg->tot ?? 0), 6),
            'target_active_total_debt' => round((float) ($targetActiveAgg->tot ?? 0), 6),
            'source_interactions_total' => Schema::connection($this->sourceConnName)->hasTable('gestiones_sp')
                ? (int) $this->sourceDb()->table('gestiones_sp')->count()
                : 0,
            'target_interactions_total' => (int) $this->targetDb()->table('interactions')
                ->where('source_system', 'escarperu_production.gestiones_sp')
                ->count(),
        ];
    }

    protected function resolveAdvisorFromExtraFields(mixed $extraFields): ?int
    {
        if (empty($extraFields)) {
            return null;
        }
        $decoded = is_string($extraFields) ? json_decode($extraFields, true) : (is_array($extraFields) ? $extraFields : null);
        if (! is_array($decoded)) {
            return null;
        }
        foreach (['asesor', 'advisor', 'usuario', 'agente'] as $key) {
            if (! empty($decoded[$key]) && is_string($decoded[$key])) {
                $found = $this->advisorLookup[self::normalizeOfficialKey($decoded[$key])] ?? null;
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    protected function getCursorLastId(string $cursorKey): int
    {
        $row = $this->targetDb()->table('production_import_cursors')->where('cursor_key', $cursorKey)->first();

        return $row ? (int) $row->last_source_id : 0;
    }

    protected function saveCursor(string $cursorKey, int $lastSourceId, ?int $runId, int $delta): void
    {
        $now = Carbon::now('America/Lima')->toDateTimeString();
        $existing = $this->targetDb()->table('production_import_cursors')->where('cursor_key', $cursorKey)->first();

        if ($existing) {
            $this->targetDb()->table('production_import_cursors')->where('cursor_key', $cursorKey)->update([
                'last_source_id' => max((int) $existing->last_source_id, $lastSourceId),
                'last_run_id' => $runId,
                'total_processed' => (int) $existing->total_processed + $delta,
                'last_cutoff_at' => $now,
                'updated_at' => $now,
            ]);
        } else {
            $this->targetDb()->table('production_import_cursors')->insert([
                'cursor_key' => $cursorKey,
                'last_source_id' => $lastSourceId,
                'last_run_id' => $runId,
                'total_processed' => $delta,
                'last_cutoff_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    protected function pushRejection(
        array &$batchRejections,
        array &$stats,
        string $entityType,
        string $sourceId,
        string $reasonCode,
        string $reasonDetail
    ): void {
        $stats['rejected']++;
        $stats['rejections_by_reason'][$reasonCode] = ($stats['rejections_by_reason'][$reasonCode] ?? 0) + 1;
        $batchRejections[] = [
            'entity_type' => $entityType,
            'source_id' => $sourceId,
            'reason_code' => $reasonCode,
            'reason_detail' => mb_substr($reasonDetail, 0, 250),
        ];
    }

    protected function flushRejections(?int $runId, array $batchRejections): void
    {
        if ($runId === null || empty($batchRejections)) {
            return;
        }
        $now = Carbon::now('America/Lima')->toDateTimeString();
        $rows = array_map(fn (array $r) => array_merge($r, [
            'run_id' => $runId,
            'created_at' => $now,
        ]), $batchRejections);

        $this->targetDb()->table('production_import_rejections')->insert($rows);
    }

    protected function normalizeCode(string $value, string $fallback): string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value) ?: $value;
        $slug = strtoupper(trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', $ascii), '_'));

        return mb_substr($slug !== '' ? $slug : $fallback, 0, 50);
    }

    protected function sourceDb(): Connection
    {
        return DB::connection($this->sourceConnName);
    }

    protected function targetDb(): Connection
    {
        return DB::connection($this->targetConnName);
    }
}
