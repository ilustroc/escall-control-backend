<?php

namespace App\Console\Commands;

use App\Models\Advisor;
use App\Models\Client;
use App\Models\Interaction;
use App\Models\Portfolio;
use App\Models\StagingInteraction;
use App\Models\SyncCursor;
use App\Models\SyncRun;
use App\Services\SpGestionesService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class ExtractHistoricalGestionesCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'escall:extract-historical
                            {--start=2026-08-02 : Fecha inicial (YYYY-MM-DD)}
                            {--end=2026-11-02 : Fecha final (YYYY-MM-DD)}
                            {--chunk-days=1 : Cantidad de días por intervalo de extracción}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Extrae el historial completo de gestiones desde el CRM en lotes diarios controlados sin alterar el cursor del scheduler de 15 minutos';

    /**
     * Execute the console command.
     */
    public function handle(SpGestionesService $service): int
    {
        $startStr = $this->option('start') ?? '2026-08-02';
        $endStr = $this->option('end') ?? '2026-11-02';
        $chunkDays = max(1, (int) ($this->option('chunk-days') ?? 1));

        $startDate = Carbon::parse($startStr, 'America/Lima')->startOfDay();
        $endDate = Carbon::parse($endStr, 'America/Lima')->endOfDay();

        $this->info("==========================================================================");
        $this->info(" ESCALL CONTROL — EXTRACCIÓN HISTÓRICA COMPLETA DE GESTIONES ");
        $this->info("==========================================================================");
        $this->info("Ventana de extracción: {$startDate->format('Y-m-d H:i:s')} a {$endDate->format('Y-m-d H:i:s')}");
        $this->info("Modalidad: Intervalos diarios de {$chunkDays} día(s), orden cronológico estricto.");
        $this->info("Aislamiento de Scheduler: El cursor incremental de 15 min NO será modificado.");
        $this->newLine();

        // 1. Obtener cursor existente para asociar la corrida sin adelantar su posición
        $cursor = SyncCursor::firstOrCreate(
            ['source_name' => 'sp_gestiones'],
            [
                'last_successful_cursor' => Carbon::now('America/Lima')->subMinutes(15),
                'status' => 'idle',
                'consecutive_failures' => 0,
            ]
        );
        $originalCursorPosition = $cursor->last_successful_cursor;

        // 2. Registrar ejecución histórica en sync_runs
        $syncRun = SyncRun::create([
            'sync_cursor_id' => $cursor->id,
            'source_min_at' => $startDate,
            'source_max_at' => $endDate,
            'started_at' => Carbon::now('America/Lima'),
            'status' => 'running',
            'trigger' => 'historical',
        ]);

        $totalFetched = 0;
        $totalInserted = 0;
        $totalDuplicate = 0;
        $totalObserved = 0;
        $intervalsCount = 0;
        $failedIntervals = 0;

        $cursorDay = $startDate->copy();

        try {
            while ($cursorDay->lessThanOrEqualTo($endDate)) {
                $intervalStart = $cursorDay->copy()->startOfDay();
                $intervalEnd = $cursorDay->copy()->addDays($chunkDays - 1)->endOfDay();
                if ($intervalEnd->greaterThan($endDate)) {
                    $intervalEnd = $endDate->copy();
                }

                $intervalLabel = $intervalStart->format('Y-m-d') . ' al ' . $intervalEnd->format('Y-m-d');
                $intervalsCount++;

                try {
                    // Llamar exclusivamente en modo lectura a mysql_origen
                    $rawRows = DB::connection('mysql_origen')->select(
                        SpGestionesService::SP_NAME,
                        [$intervalStart->format('Y-m-d H:i:s'), $intervalEnd->format('Y-m-d H:i:s')]
                    );

                    $fetchedInInterval = count($rawRows);
                    $totalFetched += $fetchedInInterval;

                    if ($fetchedInInterval === 0) {
                        $this->line(" [{$intervalLabel}] Obtenidos: 0 | Sin gestiones en origen.");
                    } else {
                        $stats = $service->processRows($rawRows, $syncRun);

                        $totalInserted += $stats['inserted'];
                        $totalDuplicate += $stats['duplicate'];
                        $totalObserved += $stats['observed'];

                        $this->line(sprintf(
                            " [%s] Obtenidos: %-5d | Insertados: %-5d | Duplicados: %-5d | Observados: %-5d",
                            $intervalLabel,
                            $fetchedInInterval,
                            $stats['inserted'],
                            $stats['duplicate'],
                            $stats['observed']
                        ));
                    }
                } catch (Throwable $e) {
                    $failedIntervals++;
                    $this->error(" [{$intervalLabel}] ERROR: " . $e->getMessage());
                }

                $cursorDay->addDays($chunkDays);
            }

            // Finalizar registro de sync_run
            $syncRun->update([
                'finished_at' => Carbon::now('America/Lima'),
                'fetched_count' => $totalFetched,
                'valid_count' => $totalInserted + $totalDuplicate,
                'observed_count' => $totalObserved,
                'inserted_count' => $totalInserted,
                'duplicate_count' => $totalDuplicate,
                'status' => $failedIntervals === 0 ? 'success' : 'partial',
                'error_summary' => $failedIntervals > 0 ? "Fallaron {$failedIntervals} intervalos" : null,
            ]);

            // Reasegurar que el cursor de 15 minutos NO fue modificado
            $cursor->refresh();
            if ($cursor->last_successful_cursor !== $originalCursorPosition) {
                $cursor->update(['last_successful_cursor' => $originalCursorPosition]);
            }

            $this->newLine();
            $this->info("==========================================================================");
            $this->info(" RESUMEN AUDITABLE DE LA EXTRACCIÓN HISTÓRICA ");
            $this->info("==========================================================================");

            $totalInteractionsInDb = Interaction::count();
            $totalStagingInDb = StagingInteraction::count();
            $totalObservedInDb = StagingInteraction::where('status', 'observed')->count();
            $totalAdvisors = Advisor::count();
            $totalPortfolios = Portfolio::count();
            $unlinkedClients = Interaction::whereNull('client_id')->count();

            $this->table(
                ['Métrica', 'Valor'],
                [
                    ['Intervalos procesados', $intervalsCount],
                    ['Total filas recuperadas del SP', $totalFetched],
                    ['Nuevas gestiones insertadas en interactions', $totalInserted],
                    ['Duplicados detectados y omitidos (SHA-256)', $totalDuplicate],
                    ['Observaciones registradas en staging', $totalObserved],
                    ['Total acumulado en interactions', $totalInteractionsInDb],
                    ['Total acumulado en staging', $totalStagingInDb],
                    ['Observaciones pendientes en staging', $totalObservedInDb],
                    ['Asesores homologados en el sistema', $totalAdvisors],
                    ['Carteras homologadas en el sistema', $totalPortfolios],
                    ['Gestiones con cliente pendiente de asignación', $unlinkedClients],
                    ['Cursor 15 minutos preservado en', $cursor->last_successful_cursor ?? 'N/A'],
                    ['Estado final de la ejecución', $syncRun->status],
                ]
            );

            // Desglose de motivos de observaciones pendientes si hubiese alguna
            if ($totalObservedInDb > 0) {
                $this->newLine();
                $this->warn("=== DESGLOSE DE MOTIVOS DE OBSERVACIÓN EN STAGING ===");
                $reasons = [];
                foreach (StagingInteraction::where('status', 'observed')->cursor() as $stg) {
                    foreach ($stg->validation_errors ?? ['Sin detalle'] as $err) {
                        $reasons[$err] = ($reasons[$err] ?? 0) + 1;
                    }
                }
                arsort($reasons);
                foreach ($reasons as $err => $cnt) {
                    $this->line(sprintf("  • %-60s : %d", $err, $cnt));
                }
            } else {
                $this->info("✓ 0 observaciones pendientes en staging. Todos los registros fueron clasificados como procesados o duplicados.");
            }

            $this->newLine();
            return Command::SUCCESS;
        } catch (Throwable $e) {
            $syncRun->update([
                'finished_at' => Carbon::now('America/Lima'),
                'status' => 'failed',
                'error_summary' => $e->getMessage(),
            ]);

            $this->error("Fallo crítico en la extracción histórica: " . $e->getMessage());
            return Command::FAILURE;
        }
    }
}
