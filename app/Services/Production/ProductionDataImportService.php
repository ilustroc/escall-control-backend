<?php

namespace App\Services\Production;

use App\Services\DatabaseGuard;
use Carbon\Carbon;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Motor ETL seguro para importar físicamente datos operativos desde
 * escarperu_production (production_readonly) hacia escarperu_control (mysql).
 *
 * Garantías:
 * - Solo lectura estricta en origen (protegido por DatabaseGuard).
 * - Nunca ejecuta SP, TRUNCATE, DELETE masivo ni migraciones sobre origen.
 * - Upsert idempotente por lotes con cursores reanudables y bloqueo de concurrencia.
 * - Preserva ceros iniciales en documentos y teléfonos.
 * - Preserva ocurrencias repetidas legítimas usando gestiones_sp.id en source_fingerprint.
 * - No inventa asesores, correos, carteras, clientes ni pagos efectivos.
 * - Registra rechazos sanitizados (sin PII) en production_import_rejections.
 */
class ProductionDataImportService
{
    public const LOCK_KEY = 'escall:production-data-import:lock';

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

    public function __construct()
    {
        $this->sourceConnName = (string) config('escall.production_readonly_connection', 'production_readonly');
        $this->targetConnName = (string) config('database.default', 'mysql');
    }

    /**
     * Ejecuta el proceso ETL con las opciones indicadas.
     *
     * @param array{
     *   only?: string,
     *   batch?: int,
     *   dry_run?: bool,
     *   from?: ?string,
     *   to?: ?string,
     *   limit?: ?int,
     *   reset_cursor?: bool,
     *   source_connection?: ?string,
     *   target_connection?: ?string
     * } $options
     */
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
            // 1. Verificar seguridad de ambas conexiones (DATABASE() y CURRENT_USER())
            $identities = $this->verifyConnections();

            // Deshabilitar query log para control de memoria en lotes grandes
            $this->sourceDb()->disableQueryLog();
            $this->targetDb()->disableQueryLog();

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
                'read' => 0,
                'inserted' => 0,
                'updated' => 0,
                'skipped' => 0,
                'rejected' => 0,
                'promises_upserted' => 0,
                'rejections_by_reason' => [],
                'parity' => [],
            ];

            // 2. Sincronizar catálogos base (carteras, alias, periodos/versiones, tipificaciones y homologaciones)
            $this->syncCatalogs($dryRun, $stats);
            $this->loadAdvisorLookup();

            // 3. Importar clientes, cuentas y asignaciones
            if ($scope === 'clients' || $scope === 'all') {
                $this->importAssignmentsAndClients($batchSize, $dryRun, $limit, $resetCursor, $runId, $stats);
            }

            // 4. Importar gestiones históricas y promesas identificadas
            if ($scope === 'interactions' || $scope === 'all') {
                $this->importInteractionsAndPromises($batchSize, $dryRun, $from, $to, $limit, $resetCursor, $runId, $stats);
            }

            // 5. Verificación de paridad (cantidades y saldos activos)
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
            if (! $dryRun && $runId !== null) {
                $this->targetDb()->table('production_import_runs')->where('id', $runId)->update([
                    'status' => 'failed',
                    'error_summary' => mb_substr($e->getMessage(), 0, 490),
                    'duration_ms' => (int) round((microtime(true) - $t0) * 1000),
                    'finished_at' => Carbon::now('America/Lima')->toDateTimeString(),
                    'updated_at' => Carbon::now('America/Lima')->toDateTimeString(),
                ]);
            }
            throw $e;
        } finally {
            $lock->release();
        }
    }

    /**
     * Verifica SELECT DATABASE() y CURRENT_USER() en ambas conexiones y aplica DatabaseGuard.
     *
     * @return array{source_database: string, source_user: string, target_database: string, target_user: string}
     */
    public function verifyConnections(): array
    {
        // 1. Destino debe pasar DatabaseGuard (bloquea escarperu_production, escarperu_software, ESCALL)
        DatabaseGuard::assertSafeDatabase($this->targetConnName);

        // 2. Origen debe estar protegido en modo solo lectura estricto
        $source = $this->sourceDb();
        DatabaseGuard::attachReadOnlyGuard($source);

        $target = $this->targetDb();

        $sourceInfo = $this->inspectConnectionIdentity($source);
        $targetInfo = $this->inspectConnectionIdentity($target);

        if (
            $source->getDriverName() !== 'sqlite'
            && $target->getDriverName() !== 'sqlite'
            && strtolower($sourceInfo['database']) === strtolower($targetInfo['database'])
        ) {
            throw new RuntimeException(
                "Error de seguridad: origen y destino apuntan a la misma base de datos '{$sourceInfo['database']}'."
            );
        }

        return [
            'source_database' => $sourceInfo['database'],
            'source_user' => $sourceInfo['user'],
            'target_database' => $targetInfo['database'],
            'target_user' => $targetInfo['user'],
        ];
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

        // A. Carteras -> portfolios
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
            } else {
                if ($dryRun) {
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
            }

            $this->carteraMap[(int) $c->id] = $portfolioId;
            $this->portfolioLookup[$this->normalizeKey($name)] = $portfolioId;
            $this->portfolioLookup[$this->normalizeKey($code)] = $portfolioId;
            $stats['catalogs']['portfolios']++;
        }

        // B. Cartera aliases -> portfolio_aliases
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
                $this->portfolioLookup[$this->normalizeKey($aliasRaw)] = $portfolioId;
                $stats['catalogs']['portfolio_aliases']++;
            }
        }

        // Cargar también portfolios y aliases existentes en destino para lookups completos
        foreach ($this->targetDb()->table('portfolios')->get() as $p) {
            $this->portfolioLookup[$this->normalizeKey((string) $p->name)] = (int) $p->id;
            $this->portfolioLookup[$this->normalizeKey((string) $p->code)] = (int) $p->id;
        }
        foreach ($this->targetDb()->table('portfolio_aliases')->get() as $pa) {
            $this->portfolioLookup[$this->normalizeKey((string) $pa->alias_raw)] = (int) $pa->portfolio_id;
        }

        // C. Asignacion versiones -> assignment_periods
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
                } else {
                    if ($dryRun) {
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
                }

                $this->versionMap[(int) $v->id] = [
                    'period_id' => $periodId,
                    'is_active' => $isActive,
                    'periodo' => $date->toDateString(),
                ];
                $stats['catalogs']['periods']++;
            }
        }

        // D. Tipificaciones -> contact_results & tipificaciones_homologaciones -> contact_result_aliases
        $this->syncTipificaciones($dryRun, $stats, $now);
    }

    protected function syncTipificaciones(bool $dryRun, array &$stats, string $now): void
    {
        // Asegurar grupos base si aún no existen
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

        // Cargar contact_results existentes en destino
        foreach ($this->targetDb()->table('contact_results')->get() as $cr) {
            $entry = ['id' => (int) $cr->id, 'generates_promise' => (bool) $cr->generates_promise];
            $this->tipificacionLookup[$this->normalizeKey((string) $cr->code)] = $entry;
            $this->tipificacionLookup[$this->normalizeKey((string) $cr->name)] = $entry;
        }
        foreach ($this->targetDb()->table('contact_result_aliases')->get() as $cra) {
            $cr = $this->targetDb()->table('contact_results')->where('id', $cra->contact_result_id)->first();
            if ($cr) {
                $this->tipificacionLookup[$this->normalizeKey((string) $cra->alias_raw)] = [
                    'id' => (int) $cr->id,
                    'generates_promise' => (bool) $cr->generates_promise,
                ];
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
            $tipo = strtoupper(trim((string) $t->tipo_contacto));

            $groupCode = str_contains($tipo, 'NO EFECTIVO') || str_contains($tipo, 'INDIRECTO')
                ? 'CI'
                : (str_contains($tipo, 'EFECTIVO') || str_contains($tipo, 'DIRECTO') ? 'CD' : 'NC');
            $groupId = $groupMap[$groupCode] ?? ($groupMap['NC'] ?? array_values($groupMap)[0] ?? null);

            $generatesPromise = in_array($code, ['PDP', 'PP', 'CP', 'COMPROMISO'], true)
                || str_contains(strtoupper($desc), 'PROMESA')
                || str_contains(strtoupper($desc), 'COMPROMISO');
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
            $this->tipificacionLookup[$this->normalizeKey($code)] = $entry;
            $this->tipificacionLookup[$this->normalizeKey($desc)] = $entry;
            $this->tipificacionLookup[$this->normalizeKey("{$code} - {$desc}")] = $entry;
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
                    $this->tipificacionLookup[$this->normalizeKey($alias)] = $targetEntry;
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
            $this->advisorLookup[$this->normalizeKey((string) $adv->code)] = (int) $adv->id;
            $this->advisorLookup[$this->normalizeKey((string) $adv->name)] = (int) $adv->id;
        }
    }

    protected function importAssignmentsAndClients(
        int $batchSize,
        bool $dryRun,
        ?int $limit,
        bool $resetCursor,
        ?int $runId,
        array &$stats
    ): void {
        $cursorKey = 'asignaciones';
        $lastId = $resetCursor ? 0 : $this->getCursorLastId($cursorKey);
        $processed = 0;

        while (true) {
            $take = $limit !== null ? min($batchSize, max(0, $limit - $processed)) : $batchSize;
            if ($take <= 0) {
                break;
            }

            $rows = $this->sourceDb()
                ->table('asignaciones')
                ->where('id', '>', $lastId)
                ->orderBy('id')
                ->limit($take)
                ->get();

            if ($rows->isEmpty()) {
                break;
            }

            $batchRejections = [];
            $now = Carbon::now('America/Lima')->toDateTimeString();

            $processor = function () use ($rows, $dryRun, $now, &$stats, &$batchRejections, &$lastId, &$processed): void {
                foreach ($rows as $row) {
                    $lastId = (int) $row->id;
                    $processed++;
                    $stats['read']++;

                    // Preservar ceros iniciales estrictamente como string
                    $doc = trim((string) ($row->documento ?? ''));
                    $codigo = trim((string) ($row->codigo ?? ''));
                    $portfolioId = $this->carteraMap[(int) $row->cartera_id] ?? null;
                    $versionMeta = $this->versionMap[(int) $row->version_id] ?? null;

                    if ($doc === '' || $codigo === '') {
                        $this->pushRejection($batchRejections, $stats, 'asignacion', (string) $row->id, 'MISSING_IDENTIFIER', 'Documento o codigo vacio en origen.');
                        continue;
                    }

                    if ($portfolioId === null || $versionMeta === null) {
                        $this->pushRejection($batchRejections, $stats, 'asignacion', (string) $row->id, 'INVALID_RELATION', 'Cartera o version de asignacion no encontrada.');
                        continue;
                    }

                    $docType = strlen($doc) === 11 ? 'RUC' : (strlen($doc) === 8 ? 'DNI' : 'DOC');
                    $fullName = trim((string) ($row->nombre_cliente ?? '')) ?: 'TITULAR SIN NOMBRE';
                    $capital = round((float) ($row->deuda_capital ?? 0), 2);
                    $totalDebt = round((float) ($row->deuda_total ?? 0), 2);
                    $paymentStatus = trim((string) ($row->estado_pago ?? '')) ?: null;
                    $isActiveVersion = (bool) $versionMeta['is_active'];

                    if ($dryRun) {
                        $existsClient = $this->targetDb()->table('clients')
                            ->where('document_type', $docType)
                            ->where('document_number', $doc)
                            ->exists();
                        if ($existsClient) {
                            $stats['updated']++;
                        } else {
                            $stats['inserted']++;
                        }
                        continue;
                    }

                    // 1. Upsert Client (preservando ceros iniciales)
                    $existingClient = $this->targetDb()->table('clients')
                        ->where('document_type', $docType)
                        ->where('document_number', $doc)
                        ->first();

                    $clientPayload = [
                        'full_name' => mb_substr($fullName, 0, 200),
                        'address' => $row->direccion ? mb_substr(trim((string) $row->direccion), 0, 255) : ($existingClient->address ?? null),
                        'department' => $row->departamento ? mb_substr(trim((string) $row->departamento), 0, 100) : ($existingClient->department ?? null),
                        'is_demo' => false,
                        'updated_at' => $now,
                    ];

                    if (Schema::connection($this->targetConnName)->hasColumn('clients', 'province')) {
                        $clientPayload['province'] = $row->provincia ? mb_substr(trim((string) $row->provincia), 0, 100) : ($existingClient->province ?? null);
                    }
                    if (Schema::connection($this->targetConnName)->hasColumn('clients', 'district')) {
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
                    }

                    // 2. Upsert ClientAccount (versión activa prevalece sobre histórica)
                    $existingAccount = $this->targetDb()->table('client_accounts')
                        ->where('client_id', $clientId)
                        ->where('portfolio_id', $portfolioId)
                        ->where('account_number', mb_substr($codigo, 0, 50))
                        ->first();

                    $accountStatus = $isActiveVersion ? 'activa' : 'historica';
                    if ($existingAccount) {
                        $accountId = (int) $existingAccount->id;
                        // Solo sobrescribir saldos si la fila es de versión activa o la cuenta aún no era activa
                        if ($isActiveVersion || $existingAccount->status !== 'activa') {
                            $this->targetDb()->table('client_accounts')->where('id', $accountId)->update([
                                'capital_amount' => $capital,
                                'total_debt' => $totalDebt,
                                'payment_status' => $paymentStatus,
                                'entity_name_raw' => $row->entidad ? mb_substr(trim((string) $row->entidad), 0, 150) : $existingAccount->entity_name_raw,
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
                            'entity_name_raw' => $row->entidad ? mb_substr(trim((string) $row->entidad), 0, 150) : null,
                            'account_number' => mb_substr($codigo, 0, 50),
                            'capital_amount' => $capital,
                            'interest_amount' => 0.00,
                            'total_debt' => $totalDebt,
                            'accumulated_payment' => 0.00,
                            'currency' => 'PEN',
                            'status' => $accountStatus,
                            'payment_status' => $paymentStatus,
                            'is_demo' => false,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                        $stats['inserted']++;
                    }

                    // 3. Upsert Assignment (sin inventar advisor_id)
                    $periodId = $versionMeta['period_id'];
                    $existingAssignment = $this->targetDb()->table('assignments')
                        ->where('client_account_id', $accountId)
                        ->where('assignment_period_id', $periodId)
                        ->first();

                    $assignmentStatus = $isActiveVersion ? 'vigente' : 'historica';
                    if ($existingAssignment) {
                        $this->targetDb()->table('assignments')->where('id', $existingAssignment->id)->update([
                            'status' => $assignmentStatus,
                            'updated_at' => $now,
                        ]);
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
                $this->targetDb()->transaction(function () use ($processor, &$batchRejections, $runId, $cursorKey, &$lastId, $rows): void {
                    $processor();
                    $this->flushRejections($runId, $batchRejections);
                    $this->saveCursor($cursorKey, $lastId, $runId, $rows->count());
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
        bool $resetCursor,
        ?int $runId,
        array &$stats
    ): void {
        $cursorKey = 'gestiones_sp';
        $lastId = $resetCursor ? 0 : $this->getCursorLastId($cursorKey);
        $processed = 0;

        while (true) {
            $take = $limit !== null ? min($batchSize, max(0, $limit - $processed)) : $batchSize;
            if ($take <= 0) {
                break;
            }

            $q = $this->sourceDb()
                ->table('gestiones_sp')
                ->where('id', '>', $lastId)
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

            // Pre-cargar client_ids por documento del lote para evitar N+1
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

            $batchRejections = [];
            $now = Carbon::now('America/Lima')->toDateTimeString();

            $processor = function () use ($rows, $clientIdByDoc, $dryRun, $now, &$stats, &$batchRejections, &$lastId, &$processed): void {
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

                    $portfolioId = $this->portfolioLookup[$this->normalizeKey($carteraRaw)] ?? null;
                    if ($portfolioId === null) {
                        $this->pushRejection($batchRejections, $stats, 'gestion', (string) $row->id, 'UNMAPPED_PORTFOLIO', 'Cartera de origen sin mapeo valido.');
                        continue;
                    }

                    $tipResolved = $this->tipificacionLookup[$this->normalizeKey($tipRaw)] ?? null;
                    if ($tipResolved === null) {
                        $this->pushRejection($batchRejections, $stats, 'gestion', (string) $row->id, 'UNMAPPED_TIPIFICACION', 'Tipificacion de origen no homologable.');
                        continue;
                    }

                    // Identidad estable por PK de origen (preserva ocurrencias repetidas legítimas)
                    $fingerprint = hash('sha256', "escarperu_production:gestiones_sp:{$row->id}");
                    $clientId = $clientIdByDoc[$doc] ?? null;

                    // Resolver asesor únicamente si existe en extra_fields y coincide con catálogo real
                    $advisorId = $this->resolveAdvisorFromExtraFields($row->extra_fields ?? null);

                    $commitmentDate = ! empty($row->fecha_pago) ? Carbon::parse((string) $row->fecha_pago)->toDateString() : null;
                    $commitmentAmount = $row->monto_pago !== null && (float) $row->monto_pago > 0
                        ? round((float) $row->monto_pago, 2)
                        : null;

                    if ($dryRun) {
                        $existsInt = $this->targetDb()->table('interactions')->where('source_fingerprint', $fingerprint)->exists();
                        if ($existsInt) {
                            $stats['skipped']++;
                        } else {
                            $stats['inserted']++;
                        }
                        if ($tipResolved['generates_promise'] && $commitmentDate !== null && $commitmentAmount !== null) {
                            $stats['promises_upserted']++;
                        }
                        continue;
                    }

                    // Actualizar teléfono en cliente si el cliente existe y no tenía teléfono
                    if ($clientId !== null && $phone !== null) {
                        $this->targetDb()->table('clients')
                            ->where('id', $clientId)
                            ->whereNull('phone')
                            ->update(['phone' => mb_substr($phone, 0, 30), 'updated_at' => $now]);
                    }

                    $existingInteraction = $this->targetDb()->table('interactions')
                        ->where('source_fingerprint', $fingerprint)
                        ->first();

                    $payload = [
                        'managed_at' => (string) $row->fecha_gestion,
                        'client_id' => $clientId,
                        'advisor_id' => $advisorId,
                        'portfolio_id' => $portfolioId,
                        'contact_result_id' => $tipResolved['id'],
                        'document_number' => mb_substr($doc, 0, 20),
                        'phone' => $phone ? mb_substr($phone, 0, 30) : null,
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

                    if ($existingInteraction) {
                        $interactionId = (int) $existingInteraction->id;
                        $this->targetDb()->table('interactions')->where('id', $interactionId)->update($payload);
                        $stats['updated']++;
                    } else {
                        $interactionId = (int) $this->targetDb()->table('interactions')->insertGetId(array_merge($payload, [
                            'source_fingerprint' => $fingerprint,
                            'created_at' => $now,
                        ]));
                        $stats['inserted']++;
                    }

                    // Compromiso de pago (estrictamente separado de pagos efectivos)
                    if ($tipResolved['generates_promise'] && $commitmentDate !== null && $commitmentAmount !== null) {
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
                $this->targetDb()->transaction(function () use ($processor, &$batchRejections, $runId, $cursorKey, &$lastId, $rows): void {
                    $processor();
                    $this->flushRejections($runId, $batchRejections);
                    $this->saveCursor($cursorKey, $lastId, $runId, $rows->count());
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
            'source_active_capital' => round((float) ($sourceActiveAgg->cap ?? 0), 2),
            'target_active_capital' => round((float) ($targetActiveAgg->cap ?? 0), 2),
            'source_active_total_debt' => round((float) ($sourceActiveAgg->tot ?? 0), 2),
            'target_active_total_debt' => round((float) ($targetActiveAgg->tot ?? 0), 2),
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
                $found = $this->advisorLookup[$this->normalizeKey($decoded[$key])] ?? null;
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

    protected function normalizeKey(string $value): string
    {
        $clean = preg_replace('/\s+/', ' ', trim($value)) ?? trim($value);

        return mb_strtoupper($clean, 'UTF-8');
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
