<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\SyncCursor;
use App\Models\SyncRun;
use App\Services\Production\ProductionReadRepository;
use App\Services\SpGestionesService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

class SyncController extends Controller
{
    public function __construct(
        protected SpGestionesService $syncService,
        protected ProductionReadRepository $prodRead
    ) {}

    /**
     * Estado consolidado del Centro de Control (Sincronización CRM + Importaciones ETL).
     */
    public function status(): JsonResponse
    {
        if ($this->prodRead->isProductionReadOnlyMode()) {
            return response()->json([
                'data' => $this->prodRead->getSyncStatus(),
            ]);
        }

        $cursor = SyncCursor::where('source_name', 'sp_gestiones')->first();
        $now = Carbon::now('America/Lima');

        $etlSummary = [
            'totalRuns' => 0,
            'failedRuns' => 0,
            'processedCount' => 0,
            'insertedCount' => 0,
            'updatedCount' => 0,
            'observedCount' => 0,
            'lastRunAt' => null,
            'lastSuccessAt' => null,
            'lastScope' => null,
            'sourceDatabase' => null,
        ];

        if (Schema::hasTable('production_import_runs')) {
            $agg = DB::table('production_import_runs')
                ->where('is_dry_run', false)
                ->selectRaw("
                    COUNT(*) AS total_runs,
                    SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed_runs,
                    COALESCE(SUM(read_count), 0) AS processed_cnt,
                    COALESCE(SUM(inserted_count), 0) AS inserted_cnt,
                    COALESCE(SUM(updated_count), 0) AS updated_cnt,
                    COALESCE(SUM(rejected_count), 0) AS observed_cnt
                ")
                ->first();

            $latestEtl = DB::table('production_import_runs')
                ->where('is_dry_run', false)
                ->orderByDesc('started_at')
                ->first();

            $latestCompletedEtl = DB::table('production_import_runs')
                ->where('is_dry_run', false)
                ->where('status', 'completed')
                ->orderByDesc('finished_at')
                ->first();

            $etlSummary = [
                'totalRuns' => (int) ($agg->total_runs ?? 0),
                'failedRuns' => (int) ($agg->failed_runs ?? 0),
                'processedCount' => (int) ($agg->processed_cnt ?? 0),
                'insertedCount' => (int) ($agg->inserted_cnt ?? 0),
                'updatedCount' => (int) ($agg->updated_cnt ?? 0),
                'observedCount' => (int) ($agg->observed_cnt ?? 0),
                'lastRunAt' => $latestEtl?->started_at ? Carbon::parse($latestEtl->started_at)->toIso8601String() : null,
                'lastSuccessAt' => $latestCompletedEtl?->finished_at
                    ? Carbon::parse($latestCompletedEtl->finished_at)->toIso8601String()
                    : ($latestCompletedEtl?->started_at ? Carbon::parse($latestCompletedEtl->started_at)->toIso8601String() : null),
                'lastScope' => $latestEtl?->scope,
                'sourceDatabase' => $latestEtl?->source_database,
            ];
        }

        $syncRunsAgg = DB::table('sync_runs')
            ->selectRaw("
                COUNT(*) AS total_runs,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed_runs,
                COALESCE(SUM(fetched_count), 0) AS processed_cnt,
                COALESCE(SUM(inserted_count), 0) AS inserted_cnt,
                COALESCE(SUM(observed_count), 0) AS observed_cnt
            ")
            ->first();

        $cadenceMinutes = 15;
        $overlapMinutes = 5;
        $schedulerEnabled = (bool) config('escall.sync_scheduler_enabled', false);

        $lastRunAt = $etlSummary['lastRunAt'] ?? $cursor?->last_run_at?->toIso8601String();
        $lastSuccess = $etlSummary['lastSuccessAt'] ?? $cursor?->last_successful_cursor?->toIso8601String();

        $nextRun = $schedulerEnabled && $cursor?->last_run_at
            ? Carbon::parse($cursor->last_run_at)->addMinutes($cadenceMinutes)->toIso8601String()
            : null;

        $isDelayed = $schedulerEnabled && $cursor && $cursor->last_run_at
            ? Carbon::parse($cursor->last_run_at)->diffInMinutes($now) > ($cadenceMinutes + 10)
            : false;

        $hasData = DB::table('clients')->where('is_demo', false)->exists()
            || $etlSummary['totalRuns'] > 0
            || (int) ($syncRunsAgg->total_runs ?? 0) > 0;

        return response()->json([
            'data' => [
                'sourceName' => $etlSummary['sourceDatabase']
                    ? "ETL {$etlSummary['sourceDatabase']}"
                    : 'ESCALL.sp_gestiones',
                'crmConnected' => $hasData,
                'status' => $etlSummary['totalRuns'] > 0
                    ? ($etlSummary['failedRuns'] > 0 && ! $etlSummary['lastSuccessAt'] ? 'error' : 'healthy')
                    : ($cursor?->status ?? 'idle'),
                'isDelayed' => $isDelayed,
                'lastSuccessfulCursor' => $lastSuccess,
                'lastRunAt' => $lastRunAt,
                'nextRunAt' => $nextRun,
                'scheduleLabel' => $schedulerEnabled ? "Cada {$cadenceMinutes} min" : 'Ejecución bajo demanda (ETL)',
                'consecutiveFailures' => (int) ($cursor?->consecutive_failures ?? 0),
                'cadenceMinutes' => $cadenceMinutes,
                'overlapMinutes' => $overlapMinutes,
                'totalRuns' => $etlSummary['totalRuns'] + (int) ($syncRunsAgg->total_runs ?? 0),
                'failedRuns' => $etlSummary['failedRuns'] + (int) ($syncRunsAgg->failed_runs ?? 0),
                'summary' => [
                    'processedCount' => $etlSummary['processedCount'] + (int) ($syncRunsAgg->processed_cnt ?? 0),
                    'insertedCount' => $etlSummary['insertedCount'] + (int) ($syncRunsAgg->inserted_cnt ?? 0),
                    'updatedCount' => $etlSummary['updatedCount'],
                    'observedCount' => $etlSummary['observedCount'] + (int) ($syncRunsAgg->observed_cnt ?? 0),
                ],
                'isSimulated' => false,
            ],
        ]);
    }

    /**
     * Historial unificado de ejecuciones (ETL production_import_runs + SyncRun).
     */
    public function runs(Request $request): JsonResponse
    {
        if ($this->prodRead->isProductionReadOnlyMode()) {
            return response()->json($this->prodRead->getSyncRuns(
                (int) $request->query('per_page', 15),
                (int) $request->query('page', 1),
                $request->query('status')
            ));
        }

        $statusFilter = $request->query('status');
        $perPage = min(max((int) $request->query('per_page', 20), 1), 50);
        $page = max((int) $request->query('page', 1), 1);

        $combined = collect();

        // 1. Corridas ETL reales (production_import_runs)
        if (Schema::hasTable('production_import_runs')) {
            $etlQuery = DB::table('production_import_runs')
                ->where('is_dry_run', false)
                ->orderByDesc('started_at')
                ->limit(100);

            if ($statusFilter) {
                $etlQuery->where('status', $statusFilter);
            }

            foreach ($etlQuery->get() as $run) {
                $scopeLabels = [
                    'all' => 'Importación ETL completa (clientes, cuentas y gestiones)',
                    'clients' => 'Importación ETL de clientes, cuentas y asignaciones',
                    'interactions' => 'Importación ETL de gestiones y tipificaciones',
                ];
                $processName = $scopeLabels[$run->scope] ?? "Importación ETL ({$run->scope})";
                $durationMs = $run->duration_ms !== null ? (int) $run->duration_ms : null;
                if ($durationMs === null && $run->started_at && $run->finished_at) {
                    $durationMs = Carbon::parse($run->started_at)->diffInMilliseconds(Carbon::parse($run->finished_at));
                }

                $combined->push([
                    'id' => 'ETL-' . $run->id,
                    'processName' => $processName,
                    'source' => $run->source_database ?: 'escarperu_production',
                    'trigger' => 'etl',
                    'status' => $run->status,
                    'sourceMinAt' => null,
                    'sourceMaxAt' => null,
                    'startedAt' => $run->started_at ? Carbon::parse($run->started_at)->toIso8601String() : null,
                    'finishedAt' => $run->finished_at ? Carbon::parse($run->finished_at)->toIso8601String() : null,
                    'durationMs' => $durationMs,
                    'durationSec' => $durationMs !== null ? (int) round($durationMs / 1000) : 0,
                    'fetchedCount' => (int) $run->read_count,
                    'processedCount' => (int) $run->read_count,
                    'validCount' => (int) $run->inserted_count + (int) $run->updated_count,
                    'insertedCount' => (int) $run->inserted_count,
                    'newCount' => (int) $run->inserted_count,
                    'updatedCount' => (int) $run->updated_count,
                    'duplicateCount' => (int) $run->skipped_count,
                    'observedCount' => (int) $run->rejected_count,
                    'errorSummary' => $run->error_summary,
                    'errorMessage' => $run->error_summary,
                ]);
            }
        }

        // 2. Corridas de sincronización SP (sync_runs)
        $syncQuery = SyncRun::with('cursor')->orderBy('started_at', 'desc')->limit(100);
        if ($statusFilter) {
            $syncQuery->where('status', $statusFilter);
        }

        foreach ($syncQuery->get() as $run) {
            $durationMs = null;
            if ($run->started_at && $run->finished_at) {
                $durationMs = $run->started_at->diffInMilliseconds($run->finished_at);
            }

            $combined->push([
                'id' => (string) $run->id,
                'processName' => 'Sincronización CRM (sp_gestiones)',
                'source' => 'CRM Cobranzas',
                'trigger' => $run->trigger,
                'status' => $run->status,
                'sourceMinAt' => $run->source_min_at?->toIso8601String(),
                'sourceMaxAt' => $run->source_max_at?->toIso8601String(),
                'startedAt' => $run->started_at?->toIso8601String(),
                'finishedAt' => $run->finished_at?->toIso8601String(),
                'durationMs' => $durationMs,
                'durationSec' => $durationMs !== null ? (int) round($durationMs / 1000) : 0,
                'fetchedCount' => $run->fetched_count,
                'processedCount' => $run->fetched_count,
                'validCount' => $run->valid_count,
                'insertedCount' => $run->inserted_count,
                'newCount' => $run->inserted_count,
                'updatedCount' => 0,
                'duplicateCount' => $run->duplicate_count,
                'observedCount' => $run->observed_count,
                'errorSummary' => $run->error_summary,
                'errorMessage' => $run->error_summary,
            ]);
        }

        $sorted = $combined->sortByDesc('startedAt')->values();
        $total = $sorted->count();
        $slice = $sorted->forPage($page, $perPage)->values();

        return response()->json([
            'data' => $slice,
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
        ]);
    }

    /**
     * Reintento manual o sincronización forzada por Administrador o Analista.
     */
    public function retry(Request $request): JsonResponse
    {
        if (($this->prodRead->isProductionReadOnlyMode() || app()->environment('production')) && ! config('escall.sync_scheduler_enabled', false)) {
            return response()->json([
                'message' => 'La sincronización SP está gestionada exclusivamente por Escall-Production y deshabilitada en ESCALL Control.',
            ], Response::HTTP_FORBIDDEN);
        }
        $user = $request->user();
        if ($user->isAdvisor() || $user->role?->slug === 'supervisor') {
            return response()->json([
                'message' => 'Únicamente Administrador y Analista pueden desencadenar la sincronización manual.',
            ], Response::HTTP_FORBIDDEN);
        }

        $forceSimulate = $request->boolean('simulate', false);
        $start = $request->filled('start') ? Carbon::parse($request->input('start')) : null;
        $end = $request->filled('end') ? Carbon::parse($request->input('end')) : null;

        try {
            $syncRun = $this->syncService->syncWindow($start, $end, 'manual', $forceSimulate);

            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'MANUAL_SYNC_TRIGGERED',
                'entity_type' => SyncRun::class,
                'entity_id' => $syncRun->id,
                'new_values' => [
                    'status' => $syncRun->status,
                    'inserted' => $syncRun->inserted_count,
                    'duplicates' => $syncRun->duplicate_count,
                ],
            ]);

            return response()->json([
                'message' => 'Ventana de sincronización ejecutada.',
                'data' => [
                    'syncRunId' => (string) $syncRun->id,
                    'status' => $syncRun->status,
                    'fetchedCount' => $syncRun->fetched_count,
                    'insertedCount' => $syncRun->inserted_count,
                    'duplicateCount' => $syncRun->duplicate_count,
                    'observedCount' => $syncRun->observed_count,
                ],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Error durante la sincronización: ' . $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }
}
