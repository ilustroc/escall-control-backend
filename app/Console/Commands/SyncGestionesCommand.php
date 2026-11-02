<?php

namespace App\Console\Commands;

use App\Services\SpGestionesService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class SyncGestionesCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'escall:sync-gestiones
                            {--start= : Fecha-hora inicial (YYYY-MM-DD HH:MM:SS)}
                            {--end= : Fecha-hora final (YYYY-MM-DD HH:MM:SS)}
                            {--trigger=scheduled : Desencadenante (scheduled, manual, retry)}
                            {--simulate : Forzar modo simulación si no hay acceso a mysql_origen}
                            {--limit= : Límite máximo de registros a procesar}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Ejecuta la sincronización incremental de gestiones desde el procedimiento ESCALL.sp_gestiones';

    /**
     * Execute the console command.
     */
    public function handle(SpGestionesService $service): int
    {
        $startOpt = $this->option('start');
        $endOpt = $this->option('end');
        $trigger = $this->option('trigger') ?? 'scheduled';
        $simulate = (bool) $this->option('simulate');
        $limit = $this->option('limit') ? (int) $this->option('limit') : null;

        $start = $startOpt ? Carbon::parse($startOpt, 'America/Lima') : null;
        $end = $endOpt ? Carbon::parse($endOpt, 'America/Lima') : null;

        $this->info("Iniciando sincronización de gestiones (Trigger: {$trigger}, Simulación: " . ($simulate ? 'SÍ' : 'NO') . ")...");

        $syncRun = $service->syncWindow($start, $end, $trigger, $simulate, $limit);

        if ($syncRun->status === 'success') {
            $this->info("Sincronización completada con éxito [ID: {$syncRun->id}]");
            $this->table(
                ['Métrica', 'Valor'],
                [
                    ['Ventana Min', $syncRun->source_min_at],
                    ['Ventana Max', $syncRun->source_max_at],
                    ['Obtenidos del SP', $syncRun->fetched_count],
                    ['Válidos', $syncRun->valid_count],
                    ['Nuevos Insertados', $syncRun->inserted_count],
                    ['Duplicados Ignorados', $syncRun->duplicate_count],
                    ['Observados', $syncRun->observed_count],
                    ['Estado', $syncRun->status],
                ]
            );
            return Command::SUCCESS;
        }

        $this->error("Fallo en la sincronización [ID: {$syncRun->id}]: " . ($syncRun->error_summary ?? 'Error desconocido'));
        return Command::FAILURE;
    }
}
