<?php

namespace App\Console\Commands;

use App\Services\LinkHistoricalInteractionsService;
use Illuminate\Console\Command;

class LinkHistoricalInteractionsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'escall:link-interactions
                            {--period= : Periodo de gestión a evaluar (formato YYYYMM, ej. 202610)}
                            {--portfolio= : Código de la cartera a filtrar (ej. EXPERTIS_OCTUBRE_2026)}
                            {--limit= : Límite máximo de gestiones a evaluar (muestra controlada)}
                            {--dry-run : Ejecutar en modo simulación sin persistir cambios}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Vincula de forma idempotente las gestiones históricas con clientes reales según documento, cartera y periodo.';

    /**
     * Execute the console command.
     */
    public function handle(LinkHistoricalInteractionsService $linkService): int
    {
        $period = $this->option('period');
        $portfolio = $this->option('portfolio');
        $limit = $this->option('limit') ? (int) $this->option('limit') : null;
        $dryRun = (bool) $this->option('dry-run');

        $this->info('==========================================================================');
        $this->info(' ESCALL CONTROL — VINCULACIÓN DE GESTIONES HISTÓRICAS CON CLIENTES REALES ');
        $this->info('==========================================================================');
        $this->line(" Filtro periodo: " . ($period ?: 'Todos los periodos'));
        $this->line(" Filtro cartera: " . ($portfolio ?: 'Todas las carteras'));
        $this->line(" Muestra máxima: " . ($limit ? "{$limit} registros" : 'Sin límite (universo completo)'));
        $this->line(" Modo Dry-Run:   " . ($dryRun ? 'SÍ (Solo simulación)' : 'NO (Persistencia activa)'));
        $this->newLine();

        $stats = $linkService->linkUnlinkedInteractions(
            periodCode: $period,
            portfolioCode: $portfolio,
            limit: $limit,
            dryRun: $dryRun
        );

        $this->table(
            ['Métrica de Vinculación', 'Cantidad'],
            [
                ['Gestiones evaluadas sin cliente', $stats['total_unlinked_evaluated']],
                ['Gestiones vinculadas exitosamente', $stats['linked_successfully']],
                ['Pendientes: Titular no figura en clientes', $stats['pending_no_client']],
                ['Pendientes: Cliente sin cuentas registradas', $stats['pending_no_accounts']],
                ['Pendientes: Cartera no coincide (cross-portfolio)', $stats['pending_portfolio_mismatch']],
                ['Pendientes: Periodo no coincide con asignación', $stats['pending_period_mismatch']],
                ['Promesas de pago vinculadas con cliente', $stats['promises_updated']],
                ['Modo de ejecución', $stats['dry_run'] ? 'Simulación (Dry-Run)' : 'Real'],
            ]
        );

        $this->newLine();
        $this->info('==========================================================================');
        $this->info(' TABLA DE CONTROL OPERACIONAL POR PERIODO Y CARTERA ');
        $this->info('==========================================================================');

        $summary = $linkService->getPortfolioPeriodSummary($period);
        $summaryTable = [];
        foreach ($summary as $row) {
            $summaryTable[] = [
                $row['periodo'],
                $row['cartera'],
                $row['clientes'],
                $row['cuentas'],
                $row['asignaciones'],
                $row['gestiones'],
                $row['vinculadas'],
                $row['pendientes'],
                $row['estado'],
            ];
        }

        $this->table(
            ['PERIODO', 'CARTERA', 'CLIENTES', 'CUENTAS', 'ASIGNACIONES', 'GESTIONES', 'VINCULADAS', 'PENDIENTES', 'ESTADO'],
            $summaryTable
        );

        $this->info('Proceso de vinculación finalizado con éxito.');

        return Command::SUCCESS;
    }
}
