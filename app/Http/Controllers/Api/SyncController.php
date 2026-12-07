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
use Symfony\Component\HttpFoundation\Response;

class SyncController extends Controller
{
    public function __construct(
        protected SpGestionesService $syncService,
        protected ProductionReadRepository $prodRead
    ) {}

    /**
     * Estado del cursor de sincronización automática.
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

        $cadenceMinutes = 15;
        $overlapMinutes = 5;

        $lastSuccess = $cursor?->last_successful_cursor;
        $nextRun = $cursor?->last_run_at
            ? Carbon::parse($cursor->last_run_at)->addMinutes($cadenceMinutes)
            : $now;

        $isDelayed = $cursor && $cursor->last_run_at
            ? Carbon::parse($cursor->last_run_at)->diffInMinutes($now) > ($cadenceMinutes + 10)
            : false;

        return response()->json([
            'data' => [
                'sourceName' => 'ESCALL.sp_gestiones',
                'status' => $cursor?->status ?? 'idle',
                'isDelayed' => $isDelayed,
                'lastSuccessfulCursor' => $lastSuccess?->toIso8601String(),
                'lastRunAt' => $cursor?->last_run_at?->toIso8601String(),
                'nextRunAt' => $nextRun->toIso8601String(),
                'consecutiveFailures' => (int) ($cursor?->consecutive_failures ?? 0),
                'cadenceMinutes' => $cadenceMinutes,
                'overlapMinutes' => $overlapMinutes,
                'isSimulated' => ! config('database.connections.mysql_origen.host') || config('database.connections.mysql_origen.host') === '127.0.0.1',
            ],
        ]);
    }

    /**
     * Historial de ejecuciones de sincronización.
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
        $query = SyncRun::with('cursor')->orderBy('started_at', 'desc');

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        $perPage = min((int) $request->query('per_page', 15), 50);
        $paginated = $query->paginate($perPage);

        $items = $paginated->getCollection()->map(function (SyncRun $run) {
            $durationMs = null;
            if ($run->started_at && $run->finished_at) {
                $durationMs = $run->started_at->diffInMilliseconds($run->finished_at);
            }

            return [
                'id' => (string) $run->id,
                'trigger' => $run->trigger,
                'status' => $run->status,
                'sourceMinAt' => $run->source_min_at?->toIso8601String(),
                'sourceMaxAt' => $run->source_max_at?->toIso8601String(),
                'startedAt' => $run->started_at?->toIso8601String(),
                'finishedAt' => $run->finished_at?->toIso8601String(),
                'durationMs' => $durationMs,
                'fetchedCount' => $run->fetched_count,
                'validCount' => $run->valid_count,
                'insertedCount' => $run->inserted_count,
                'duplicateCount' => $run->duplicate_count,
                'observedCount' => $run->observed_count,
                'errorSummary' => $run->error_summary,
            ];
        });

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
                'last_page' => $paginated->lastPage(),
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
                    'validCount' => $syncRun->valid_count,
                    'insertedCount' => $syncRun->inserted_count,
                    'duplicateCount' => $syncRun->duplicate_count,
                    'observedCount' => $syncRun->observed_count,
                    'errorSummary' => $syncRun->error_summary,
                ],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Fallo en la ejecución de la sincronización: ' . $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }
}
