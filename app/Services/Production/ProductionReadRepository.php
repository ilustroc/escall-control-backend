<?php

namespace App\Services\Production;

use App\Models\User;
use App\Services\DatabaseGuard;
use Carbon\Carbon;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Repositorio estrictamente de SOLO LECTURA para consultar la estructura real de Escall-Production
 * (escarperu_production) mediante la conexión production_readonly.
 *
 * Tablas/vistas reales soportadas:
 * - carteras, cartera_aliases
 * - asignacion_versiones (is_active = 1), asignaciones
 * - gestiones_sp, vw_gestiones_homologadas, tipificaciones, tipificaciones_homologaciones
 * - llamadas_intentos
 * - sp_ingesta_runs, sp_ingesta_cursors
 *
 * Reglas de integridad:
 * - Nunca ejecuta escrituras (protegido adicionalmente por DatabaseGuard).
 * - Nunca inventa asignaciones por asesor: escarperu_production.asignaciones no posee columna advisor_id.
 *   Si un usuario con rol Asesor intenta consultar producción sin asignación válida, el acceso se bloquea.
 * - Nunca inventa pagos ni fórmulas inexistentes: expone estado_pago de asignaciones y promesas (fecha_pago/monto_pago)
 *   derivadas de gestiones_sp.
 */
class ProductionReadRepository
{
    public function isProductionReadOnlyMode(): bool
    {
        return config('escall.data_source', 'local') === 'production_readonly';
    }

    public function connectionName(): string
    {
        return (string) config('escall.production_readonly_connection', 'production_readonly');
    }

    protected function db(): ConnectionInterface
    {
        $conn = DB::connection($this->connectionName());
        if ($conn instanceof Connection) {
            DatabaseGuard::attachReadOnlyGuard($conn);
        }

        return $conn;
    }

    /**
     * Verifica autorización de lectura operativa según rol.
     * En escarperu_production no existe asignación cliente-asesor; por seguridad se bloquea
     * el acceso no acotado para el rol Asesor hasta contar con una tabla de asignación autorizada.
     */
    public function assertCanReadOperationalData(User $user): void
    {
        if (! $user->active) {
            throw new AccessDeniedHttpException('Cuenta inactiva.');
        }

        if ($user->isAdvisor()) {
            throw new AccessDeniedHttpException(
                'Acceso bloqueado: escarperu_production no dispone de asignación individual por asesor vigente.'
            );
        }
    }

    /**
     * Carteras activas reales de Escall-Production con sus alias.
     */
    public function getCarteras(): array
    {
        $rows = $this->db()
            ->table('carteras')
            ->where('activo', 1)
            ->orderBy('nombre')
            ->get();

        $aliasesByCartera = $this->db()
            ->table('cartera_aliases')
            ->get()
            ->groupBy('cartera_id');

        return $rows->map(function ($c) use ($aliasesByCartera) {
            $aliases = ($aliasesByCartera[$c->id] ?? collect())
                ->pluck('origen_cartera')
                ->values()
                ->all();

            return [
                'id' => (string) $c->id,
                'code' => strtoupper(preg_replace('/\s+/', '_', trim((string) $c->nombre))),
                'name' => (string) $c->nombre,
                'type' => 'produccion',
                'internalPortfolioId' => (string) $c->id,
                'description' => count($aliases) > 0
                    ? 'Alias origen: '.implode(', ', $aliases)
                    : 'Cartera operativa en Escall-Production',
                'entityId' => null,
                'entityName' => (string) $c->nombre,
                'entityCode' => null,
                'aliases' => $aliases,
            ];
        })->all();
    }

    /**
     * Catálogo de tipificaciones homologadas reales (17 oficiales ordenadas por peso).
     */
    public function getTipificaciones(): array
    {
        $rows = $this->db()
            ->table('tipificaciones')
            ->where('activo', 1)
            ->orderBy('peso')
            ->get();

        $grouped = $rows->groupBy('tipo_contacto');
        $order = 1;
        $result = [];

        foreach ($grouped as $tipoContacto => $items) {
            $result[] = [
                'id' => $order,
                'code' => strtoupper(preg_replace('/\s+/', '_', (string) $tipoContacto)),
                'name' => (string) $tipoContacto,
                'order' => $order++,
                'results' => $items->map(fn ($t) => [
                    'id' => (int) $t->id,
                    'code' => (string) $t->codigo,
                    'name' => (string) $t->descripcion,
                    'label' => "{$t->codigo} - {$t->descripcion}",
                    'weight' => (int) $t->peso,
                    'contactType' => (string) $t->tipo_contacto,
                ])->values()->all(),
            ];
        }

        return $result;
    }

    /**
     * Obtiene los IDs de versiones activas (asignacion_versiones.is_active = 1).
     */
    public function getActiveVersionIds(?int $carteraId = null, ?string $periodo = null): array
    {
        $q = $this->db()
            ->table('asignacion_versiones')
            ->where('is_active', 1);

        if ($carteraId !== null) {
            $q->where('cartera_id', $carteraId);
        }

        if ($periodo !== null && $periodo !== '') {
            $q->where('periodo', $periodo);
        }

        return $q->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Lista clientes (agrupados por documento) exclusivamente sobre versiones activas de asignaciones,
     * soportando múltiples operaciones (codigo) por cliente.
     */
    public function listClients(array $filters, User $user): array
    {
        $this->assertCanReadOperationalData($user);

        $carteraId = isset($filters['portfolio_id']) && $filters['portfolio_id'] !== ''
            ? (int) $filters['portfolio_id']
            : null;
        $periodo = isset($filters['periodo']) && $filters['periodo'] !== ''
            ? (string) $filters['periodo']
            : null;

        $activeVersionIds = $this->getActiveVersionIds($carteraId, $periodo);
        if (empty($activeVersionIds)) {
            return [
                'data' => [],
                'meta' => [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => 15,
                    'total' => 0,
                    'source' => 'production_readonly',
                    'advisorAssignmentAvailable' => false,
                ],
            ];
        }

        $baseQuery = $this->db()
            ->table('asignaciones as a')
            ->join('carteras as c', 'c.id', '=', 'a.cartera_id')
            ->whereIn('a.version_id', $activeVersionIds);

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $baseQuery->where(function ($q) use ($search) {
                $q->where('a.documento', 'like', "%{$search}%")
                    ->orWhere('a.nombre_cliente', 'like', "%{$search}%")
                    ->orWhere('a.codigo', 'like', "%{$search}%");
            });
        }

        $perPage = min(max((int) ($filters['per_page'] ?? 15), 1), 100);
        $page = max((int) ($filters['page'] ?? 1), 1);

        // Agrupar por documento para consolidar clientes con múltiples operaciones
        $groupedQuery = (clone $baseQuery)
            ->select([
                'a.documento',
                DB::raw('MAX(a.nombre_cliente) as nombre_cliente'),
                DB::raw('COUNT(*) as operations_count'),
                DB::raw('COALESCE(SUM(a.deuda_capital), 0) as total_capital'),
                DB::raw('COALESCE(SUM(a.deuda_total), 0) as total_debt'),
                DB::raw('COALESCE(SUM(a.descuento), 0) as total_discount'),
                DB::raw('MAX(c.nombre) as primary_cartera'),
                DB::raw('MAX(a.cartera_id) as primary_cartera_id'),
                DB::raw('MAX(a.estado_pago) as estado_pago'),
                DB::raw('MAX(a.periodo) as periodo'),
            ])
            ->groupBy('a.documento');

        $total = (int) $this->db()
            ->query()
            ->fromSub($groupedQuery, 'sub')
            ->count();

        $rows = $groupedQuery
            ->orderByDesc('total_debt')
            ->forPage($page, $perPage)
            ->get();

        $docs = $rows->pluck('documento')->all();
        $opsByDoc = empty($docs)
            ? collect()
            : $this->db()
                ->table('asignaciones as a')
                ->join('carteras as c', 'c.id', '=', 'a.cartera_id')
                ->whereIn('a.version_id', $activeVersionIds)
                ->whereIn('a.documento', $docs)
                ->select([
                    'a.id',
                    'a.documento',
                    'a.codigo',
                    'a.cartera_id',
                    'c.nombre as cartera_nombre',
                    'a.entidad',
                    'a.producto',
                    'a.sub_producto',
                    'a.cosecha',
                    'a.deuda_capital',
                    'a.deuda_total',
                    'a.descuento',
                    'a.estado_pago',
                    'a.situacion_judicial',
                    'a.periodo',
                ])
                ->get()
                ->groupBy('documento');

        $data = $rows->map(function ($row) use ($opsByDoc) {
            $ops = ($opsByDoc[$row->documento] ?? collect())->map(fn ($op) => [
                'id' => (string) $op->id,
                'operationCode' => (string) $op->codigo,
                'portfolioId' => (string) $op->cartera_id,
                'portfolioName' => (string) $op->cartera_nombre,
                'entityName' => $op->entidad,
                'product' => $op->producto,
                'subProduct' => $op->sub_producto,
                'cosecha' => $op->cosecha,
                'capital' => (float) ($op->deuda_capital ?? 0),
                'totalDebt' => (float) ($op->deuda_total ?? 0),
                'discount' => (float) ($op->descuento ?? 0),
                'paymentStatus' => $op->estado_pago,
                'judicialStatus' => $op->situacion_judicial,
                'periodo' => (string) $op->periodo,
            ])->values()->all();

            return [
                'id' => (string) $row->documento,
                'documentNumber' => (string) $row->documento,
                'fullName' => (string) ($row->nombre_cliente ?? 'Sin nombre'),
                'portfolioId' => (string) $row->primary_cartera_id,
                'portfolioName' => (string) $row->primary_cartera,
                'operationsCount' => (int) $row->operations_count,
                'totalCapital' => round((float) $row->total_capital, 2),
                'totalDebt' => round((float) $row->total_debt, 2),
                'totalDiscount' => round((float) $row->total_discount, 2),
                'paymentStatus' => $row->estado_pago,
                'periodo' => (string) $row->periodo,
                'advisorName' => null,
                'accounts' => $ops,
            ];
        })->all();

        return [
            'data' => $data,
            'meta' => [
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
                'per_page' => $perPage,
                'total' => $total,
                'source' => 'production_readonly',
                'advisorAssignmentAvailable' => false,
            ],
        ];
    }

    /**
     * Ficha 360° real de un cliente (por documento) desde Escall-Production:
     * operaciones activas, teléfonos observados, gestiones homologadas e intentos de llamadas.
     */
    public function getClientDetail(string $documento, User $user): ?array
    {
        $this->assertCanReadOperationalData($user);

        $activeVersionIds = $this->getActiveVersionIds();
        if (empty($activeVersionIds)) {
            return null;
        }

        $operations = $this->db()
            ->table('asignaciones as a')
            ->join('carteras as c', 'c.id', '=', 'a.cartera_id')
            ->whereIn('a.version_id', $activeVersionIds)
            ->where('a.documento', $documento)
            ->select([
                'a.*',
                'c.nombre as cartera_nombre',
            ])
            ->orderByDesc('a.deuda_total')
            ->get();

        if ($operations->isEmpty()) {
            return null;
        }

        $first = $operations->first();

        // Gestiones homologadas del cliente
        $interactions = $this->queryHomologatedInteractions()
            ->where('g.documento', $documento)
            ->orderByDesc('g.fecha_gestion')
            ->limit(50)
            ->get();

        // Intentos de llamada del cliente
        $callAttempts = $this->db()
            ->table('llamadas_intentos')
            ->where('documento', $documento)
            ->orderByDesc('fecha_llamada')
            ->limit(50)
            ->get();

        // Teléfonos distintos observados en gestiones_sp y llamadas_intentos (sin inventar catálogo)
        $phones = collect()
            ->merge($interactions->pluck('telefono'))
            ->merge($callAttempts->pluck('telefono'))
            ->filter(fn ($p) => is_string($p) && trim($p) !== '')
            ->map(fn ($p) => trim((string) $p))
            ->unique()
            ->values()
            ->all();

        // Promesas derivadas de gestiones con fecha_pago / monto_pago
        $promises = $interactions
            ->filter(fn ($i) => ! empty($i->fecha_pago) || ! empty($i->monto_pago))
            ->map(fn ($i) => [
                'id' => (string) $i->id,
                'fechaGestion' => (string) $i->fecha_gestion,
                'fechaPago' => $i->fecha_pago ? (string) $i->fecha_pago : null,
                'montoPago' => $i->monto_pago !== null ? (float) $i->monto_pago : null,
                'tipificacion' => $i->tipificacion_homologada ?? $i->tipificacion,
                'observacion' => $i->observacion,
            ])
            ->values()
            ->all();

        return [
            'id' => (string) $documento,
            'documentNumber' => (string) $documento,
            'fullName' => (string) ($first->nombre_cliente ?? 'Sin nombre'),
            'department' => $first->departamento,
            'province' => $first->provincia,
            'district' => $first->distrito,
            'address' => $first->direccion,
            'operationsCount' => $operations->count(),
            'totalCapital' => round((float) $operations->sum('deuda_capital'), 2),
            'totalDebt' => round((float) $operations->sum('deuda_total'), 2),
            'totalDiscount' => round((float) $operations->sum('descuento'), 2),
            'phones' => $phones,
            'accounts' => $operations->map(fn ($op) => [
                'id' => (string) $op->id,
                'operationCode' => (string) $op->codigo,
                'portfolioId' => (string) $op->cartera_id,
                'portfolioName' => (string) $op->cartera_nombre,
                'entityName' => $op->entidad,
                'product' => $op->producto,
                'subProduct' => $op->sub_producto,
                'cosecha' => $op->cosecha,
                'subCosecha' => $op->sub_cosecha,
                'purchaseDate' => $op->fecha_compra,
                'debtType' => $op->tipo_deuda,
                'judicialStatus' => $op->situacion_judicial,
                'capital' => (float) ($op->deuda_capital ?? 0),
                'totalDebt' => (float) ($op->deuda_total ?? 0),
                'discount' => (float) ($op->descuento ?? 0),
                'paymentStatus' => $op->estado_pago,
                'periodo' => (string) $op->periodo,
            ])->values()->all(),
            'interactions' => $interactions->map(fn ($i) => $this->mapInteractionRow($i))->values()->all(),
            'callAttempts' => $callAttempts->map(fn ($c) => [
                'id' => (string) $c->id_intento,
                'calledAt' => (string) $c->fecha_llamada,
                'phone' => $c->telefono,
                'result' => $c->resultado_telefonico,
                'dialerDetection' => $c->deteccion_marcador,
                'advisorAttention' => $c->atencion_asesor,
                'closeReason' => $c->motivo_cierre,
                'advisor' => $c->asesor,
                'extension' => $c->anexo,
                'durationSeconds' => $c->duracion !== null ? (int) $c->duracion : null,
                'answeredSeconds' => $c->segundos_contestada !== null ? (int) $c->segundos_contestada : null,
            ])->values()->all(),
            'promises' => $promises,
            'source' => 'production_readonly',
            'notes' => [
                'advisorAssignmentAvailable' => false,
                'paymentsTableAvailable' => false,
            ],
        ];
    }

    /**
     * Lista gestiones homologadas desde Escall-Production (vw_gestiones_homologadas o JOIN equivalente).
     */
    public function listInteractions(array $filters, User $user): array
    {
        $this->assertCanReadOperationalData($user);

        $q = $this->queryHomologatedInteractions();

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $q->where(function ($sub) use ($search) {
                $sub->where('g.documento', 'like', "%{$search}%")
                    ->orWhere('g.telefono', 'like', "%{$search}%")
                    ->orWhere('g.nombre', 'like', "%{$search}%");
            });
        }

        if (! empty($filters['from'])) {
            $q->where('g.fecha_gestion', '>=', Carbon::parse((string) $filters['from'])->startOfDay()->toDateTimeString());
        }

        if (! empty($filters['to'])) {
            $q->where('g.fecha_gestion', '<=', Carbon::parse((string) $filters['to'])->endOfDay()->toDateTimeString());
        }

        if (! empty($filters['cartera'])) {
            $q->where('g.cartera', (string) $filters['cartera']);
        }

        $perPage = min(max((int) ($filters['per_page'] ?? 15), 1), 100);
        $page = max((int) ($filters['page'] ?? 1), 1);

        $total = (clone $q)->count();
        $rows = $q->orderByDesc('g.fecha_gestion')->forPage($page, $perPage)->get();

        return [
            'data' => $rows->map(fn ($row) => $this->mapInteractionRow($row))->all(),
            'meta' => [
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
                'per_page' => $perPage,
                'total' => $total,
                'source' => 'production_readonly',
            ],
        ];
    }

    /**
     * Estado de sincronizaciones productivas (lectura autorizada de sp_ingesta_runs y sp_ingesta_cursors).
     */
    public function getSyncStatus(): array
    {
        $latestRun = $this->db()
            ->table('sp_ingesta_runs')
            ->orderByDesc('started_at')
            ->first();

        $cursors = $this->db()
            ->table('sp_ingesta_cursors')
            ->orderBy('cursor_key')
            ->get();

        $lastSuccess = $this->db()
            ->table('sp_ingesta_runs')
            ->whereIn('status', ['completed', 'success', 'ok'])
            ->orderByDesc('finished_at')
            ->first();

        $consecutiveFailures = 0;
        $recent = $this->db()
            ->table('sp_ingesta_runs')
            ->orderByDesc('started_at')
            ->limit(10)
            ->pluck('status');

        foreach ($recent as $st) {
            if (in_array(strtolower((string) $st), ['completed', 'success', 'ok'], true)) {
                break;
            }
            $consecutiveFailures++;
        }

        return [
            'sourceName' => 'Escall-Production (sp_ingesta_runs)',
            'status' => $latestRun?->status ?? 'idle',
            'isDelayed' => false,
            'lastSuccessfulCursor' => $lastSuccess?->finished_at,
            'lastRunAt' => $latestRun?->started_at,
            'nextRunAt' => null,
            'consecutiveFailures' => $consecutiveFailures,
            'managedExternally' => true,
            'syncSchedulerEnabled' => (bool) config('escall.sync_scheduler_enabled', false),
            'cursors' => $cursors->map(fn ($c) => [
                'cursorKey' => (string) $c->cursor_key,
                'lastId' => (int) $c->last_id,
                'totalRows' => (int) $c->total_rows,
                'lastSyncedAt' => $c->last_synced_at,
            ])->all(),
        ];
    }

    /**
     * Historial de ejecuciones reales de sincronización productiva (sp_ingesta_runs).
     */
    public function getSyncRuns(int $perPage = 15, int $page = 1, ?string $status = null): array
    {
        $q = $this->db()->table('sp_ingesta_runs')->orderByDesc('started_at');
        if ($status !== null && $status !== '') {
            $q->where('status', $status);
        }

        $total = (clone $q)->count();
        $rows = $q->forPage($page, min(max($perPage, 1), 50))->get();

        return [
            'data' => $rows->map(fn ($r) => [
                'id' => (string) $r->id,
                'process' => (string) $r->process,
                'trigger' => (string) $r->trigger_source,
                'status' => (string) $r->status,
                'isDryRun' => (bool) $r->is_dry_run,
                'sourceMinAt' => $r->period_from,
                'sourceMaxAt' => $r->period_to,
                'startedAt' => $r->started_at,
                'finishedAt' => $r->finished_at,
                'durationMs' => $r->duration_ms !== null ? (int) $r->duration_ms : null,
                'fetchedCount' => (int) $r->fetched_count,
                'validCount' => (int) $r->valid_count,
                'insertedCount' => (int) $r->inserted_count,
                'updatedCount' => (int) $r->updated_count,
                'unchangedCount' => (int) $r->unchanged_count,
                'rejectedCount' => (int) $r->rejected_count,
                'errorCode' => $r->error_code,
                'errorMessage' => $r->error_message,
            ])->all(),
            'meta' => [
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / max($perPage, 1))),
                'per_page' => $perPage,
                'total' => $total,
                'source' => 'production_readonly',
            ],
        ];
    }

    /**
     * Consulta gestiones homologadas usando vw_gestiones_homologadas si existe en MySQL/MariaDB,
     * o JOIN equivalente directo sobre gestiones_sp + tipificaciones_homologaciones + tipificaciones.
     */
    protected function queryHomologatedInteractions()
    {
        $schema = Schema::connection($this->connectionName());
        if ($schema->hasTable('vw_gestiones_homologadas')) {
            return $this->db()->table('vw_gestiones_homologadas as g');
        }

        return $this->db()
            ->table('gestiones_sp as g')
            ->leftJoin('tipificaciones_homologaciones as h', function ($join) {
                $join->on('h.tipificacion_original', '=', 'g.tipificacion')
                    ->where('h.activo', '=', 1);
            })
            ->leftJoin('tipificaciones as t', function ($join) {
                $join->on('t.id', '=', 'h.tipificacion_id')
                    ->where('t.activo', '=', 1);
            })
            ->select([
                'g.*',
                't.codigo as codigo_homologado',
                't.descripcion as tipificacion_descripcion',
                't.tipo_contacto as contacto_homologado',
                't.peso as peso_homologado',
            ]);
    }

    protected function mapInteractionRow(object $row): array
    {
        $homologatedLabel = $row->tipificacion_homologada
            ?? (isset($row->codigo_homologado, $row->tipificacion_descripcion)
                ? "{$row->codigo_homologado} - {$row->tipificacion_descripcion}"
                : 'SIN HOMOLOGAR');

        return [
            'id' => (string) $row->id,
            'customerId' => (string) ($row->documento ?? ''),
            'customerName' => (string) ($row->nombre ?? 'Titular'),
            'customerDoc' => (string) ($row->documento ?? ''),
            'advisorId' => null,
            'advisorName' => null,
            'portfolioId' => null,
            'portfolioName' => (string) ($row->cartera ?? ''),
            'phone' => $row->telefono,
            'managedAt' => (string) $row->fecha_gestion,
            'statusRaw' => $row->status,
            'tipificacionRaw' => $row->tipificacion,
            'codigoHomologado' => $row->codigo_homologado ?? null,
            'tipificacionHomologada' => $homologatedLabel,
            'contactoHomologado' => $row->contacto_homologado ?? null,
            'pesoHomologado' => isset($row->peso_homologado) ? (int) $row->peso_homologado : null,
            'observation' => $row->observacion,
            'promiseDate' => $row->fecha_pago,
            'promiseAmount' => $row->monto_pago !== null ? (float) $row->monto_pago : null,
        ];
    }
}
