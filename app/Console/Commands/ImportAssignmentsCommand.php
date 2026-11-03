<?php

namespace App\Console\Commands;

use App\Services\ImportService;
use App\Services\LinkHistoricalInteractionsService;
use Illuminate\Console\Command;

class ImportAssignmentsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'escall:import-assignments
                            {file : Ruta del archivo oficial (.csv, .tsv, .xlsx)}
                            {--period= : Código del periodo (ej. 202610)}
                            {--portfolio= : Cartera comercial interna (TEC_CENTER, KP_INVEST)}
                            {--link : Ejecutar automáticamente la vinculación de gestiones tras importar}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Importa un archivo oficial de asignaciones y valida clientes, cuentas y periodos.';

    /**
     * Execute the console command.
     */
    public function handle(ImportService $importService, LinkHistoricalInteractionsService $linkService): int
    {
        $filePath = $this->argument('file');
        $period = $this->option('period');
        $portfolio = $this->option('portfolio') ?? 'TEC_CENTER';

        if (! file_exists($filePath)) {
            $this->error("El archivo especificado no existe: {$filePath}");
            return 1;
        }

        if (! $period || strlen($period) !== 6) {
            $this->error("Debe especificar un periodo válido de 6 dígitos con --period=YYYYMM (ej. --period=202610).");
            return 1;
        }

        $fileName = basename($filePath);

        $this->info('==========================================================================');
        $this->info(' ESCALL CONTROL — IMPORTACIÓN OFICIAL DE ASIGNACIONES ');
        $this->info('==========================================================================');
        $this->line(" Archivo: {$fileName}");
        $this->line(" Periodo: {$period}");
        $this->line(" Cartera: {$portfolio}");
        $this->newLine();

        $this->info("Procesando archivo con validación multiformato y asignación a cartera comercial...");
        $import = $importService->processAssignments($filePath, $fileName, $period, $portfolio);

        $this->table(
            ['Métrica de Carga', 'Valor'],
            [
                ['ID de Importación', $import->id],
                ['Estado', $import->status],
                ['Total Filas', $import->total_rows],
                ['Filas Válidas', $import->valid_rows],
                ['Filas Observadas', $import->observed_rows],
            ]
        );

        if ($import->observed_rows > 0) {
            $this->warn("Se detectaron {$import->observed_rows} filas con advertencias. Revisa staging o el historial de cargas.");
        }

        if ($this->option('link')) {
            $this->newLine();
            $this->info("Ejecutando vinculación histórica automática para el periodo {$period}...");
            $stats = $linkService->linkUnlinkedInteractions(periodCode: $period);

            $this->table(
                ['Métrica de Vinculación', 'Cantidad'],
                [
                    ['Gestiones evaluadas sin cliente', $stats['total_unlinked_evaluated'] ?? 0],
                    ['Gestiones vinculadas exitosamente', $stats['linked_successfully'] ?? 0],
                    ['Pendientes: Titular no figura en clientes', $stats['pending_no_client'] ?? 0],
                    ['Pendientes: Cartera no coincide (cross-portfolio)', $stats['pending_portfolio_mismatch'] ?? 0],
                    ['Promesas de pago vinculadas', $stats['promises_updated'] ?? 0],
                ]
            );
        }

        $this->info("Importación completada con éxito.");
        return 0;
    }
}
