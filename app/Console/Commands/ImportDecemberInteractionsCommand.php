<?php

namespace App\Console\Commands;

use App\Services\Production\ProductionDataImportService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class ImportDecemberInteractionsCommand extends Command
{
    protected $signature = 'escall:import-december-interactions
        {--from=2026-12-01 : Fecha efectiva inicial (YYYY-MM-DD)}
        {--to= : Fecha efectiva final (por defecto hoy en America/Lima)}
        {--batch=1000 : Tamaño de lote}
        {--dry-run : Analiza diferencias y simula sin escribir en base de datos}';

    protected $description = 'Analiza diferencias e importa incrementalmente gestiones reales de diciembre 2026 desde gestiones_sp usando fecha efectiva de gestión (sin tablas de llamadas ni reiniciar histórico).';

    public function handle(ProductionDataImportService $importer): int
    {
        $from = (string) $this->option('from') ?: '2026-12-01';
        $to = (string) ($this->option('to') ?: Carbon::now('America/Lima')->toDateString());
        $batch = max(100, min(5000, (int) $this->option('batch')));
        $dryRun = (bool) $this->option('dry-run');

        $fromDt = Carbon::parse($from, 'America/Lima')->startOfDay()->toDateTimeString();
        $toDt = Carbon::parse($to, 'America/Lima')->endOfDay()->toDateTimeString();

        // 1. Diagnóstico comparativo en destino (escarperu_control)
        $localDecCount = (int) DB::table('interactions')
            ->where('is_demo', false)
            ->whereBetween('managed_at', [$fromDt, $toDt])
            ->count();

        $lastEtlFinished = Schema::hasTable('production_import_runs')
            ? DB::table('production_import_runs')
                ->where('is_dry_run', false)
                ->where('status', 'completed')
                ->whereIn('scope', ['all', 'interactions'])
                ->orderByDesc('finished_at')
                ->value('finished_at')
            : null;

        $lastRejected = Schema::hasTable('production_import_rejections')
            ? (int) DB::table('production_import_rejections')
                ->where('entity_type', 'gestion')
                ->where('created_at', '>=', $fromDt)
                ->count()
            : 0;

        $this->info("Diagnóstico incremental de diciembre ({$from} a {$to}):");
        $this->line(" - Gestiones reales en escarperu_control (rango): {$localDecCount}");
        $this->line(' - Última corrida ETL completada: ' . ($lastEtlFinished ?: 'Sin registro previo'));
        $this->line(" - Rechazos ETL registrados en el periodo: {$lastRejected}");

        // 2. Ejecutar importador ETL endurecido en modo incremental (solo interactions, por fecha efectiva)
        try {
            $result = $importer->run([
                'only' => 'interactions',
                'from' => $from,
                'to' => $to,
                'batch' => $batch,
                'dry_run' => $dryRun,
            ]);
        } catch (Throwable $e) {
            $this->error('Error al ejecutar la importación incremental de diciembre: ' . $e->getMessage());
            return self::FAILURE;
        }

        $stats = $result['stats'] ?? $result;
        $this->table(
            ['Métrica', 'Valor'],
            [
                ['Modo', $dryRun ? 'DRY-RUN (simulación)' : 'IMPORTACIÓN REAL INCREMENTAL'],
                ['Rango efectivo', "{$from} a {$to}"],
                ['Leídas en origen (gestiones_sp)', (string) ($stats['read'] ?? $stats['read_count'] ?? 0)],
                ['Importadas (nuevas)', (string) ($stats['inserted'] ?? $stats['inserted_count'] ?? 0)],
                ['Omitidas (ya existentes / idempotencia)', (string) ($stats['skipped'] ?? $stats['skipped_count'] ?? 0)],
                ['Rechazadas / ambiguas', (string) ($stats['rejected'] ?? $stats['rejected_count'] ?? 0)],
            ]
        );

        return self::SUCCESS;
    }
}
