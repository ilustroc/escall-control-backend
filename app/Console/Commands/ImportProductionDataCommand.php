<?php

namespace App\Console\Commands;

use App\Services\Production\ProductionDataImportService;
use Illuminate\Console\Command;
use Throwable;

class ImportProductionDataCommand extends Command
{
    protected $signature = 'escall:import-production
                            {--only=all : Alcance de importación: clients, interactions o all}
                            {--batch=1000 : Tamaño de lote por transacción (1-5000)}
                            {--dry-run : Simular lectura y validaciones sin escribir en escarperu_control}
                            {--from= : Fecha inicial opcional para gestiones (YYYY-MM-DD)}
                            {--to= : Fecha final opcional para gestiones (YYYY-MM-DD)}
                            {--limit= : Límite máximo opcional de registros por etapa}
                            {--from-id= : ID inicial opcional para reprocesar un rango puntual sin alterar el cursor global}
                            {--reset-cursor : Reiniciar cursor para reprocesar desde ID 0 de forma idempotente}';

    protected $description = 'Importa físicamente clientes, cuentas, asignaciones y gestiones reales desde escarperu_production (solo lectura) hacia escarperu_control.';

    public function handle(ProductionDataImportService $importer): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $only = (string) $this->option('only');
        $batch = (int) $this->option('batch');

        $this->info('ESCALL Control — Importación ETL desde Escall-Production');
        $this->line(sprintf(
            'Modo: %s | Alcance: %s | Lote: %d',
            $dryRun ? 'DRY-RUN (sin escrituras)' : 'ESCRITURA EN DESTINO',
            $only,
            $batch
        ));

        if ($dryRun) {
            $this->warn('AVISO: --dry-run valida lectura, homologación y reglas de negocio sin escribir en destino, pero no sustituye una validación SQL real en MariaDB sobre una base desechable.');
        }

        try {
            $result = $importer->run([
                'only' => $only,
                'batch' => $batch,
                'dry_run' => $dryRun,
                'from' => $this->option('from') ?: null,
                'to' => $this->option('to') ?: null,
                'limit' => $this->option('limit') ? (int) $this->option('limit') : null,
                'from_id' => $this->option('from-id') ? (int) $this->option('from-id') : null,
                'reset_cursor' => (bool) $this->option('reset-cursor'),
            ]);

            $conn = $result['connections'];
            $this->table(
                ['Conexión', 'Base de datos (SELECT DATABASE())', 'Usuario (CURRENT_USER())'],
                [
                    ['Origen (solo lectura)', $conn['source_database'], $conn['source_user']],
                    ['Destino (control)', $conn['target_database'], $conn['target_user']],
                ]
            );

            $this->table(
                ['Métrica', 'Cantidad'],
                [
                    ['Leídos', $result['read']],
                    ['Insertados', $result['inserted']],
                    ['Actualizados', $result['updated']],
                    ['Omitidos', $result['skipped']],
                    ['Rechazados (auditados sin PII)', $result['rejected']],
                    ['Compromisos de pago (no pagos efectivos)', $result['promises_upserted']],
                    ['Duración (ms)', $result['duration_ms'] ?? 0],
                ]
            );

            if (! empty($result['rejections_by_reason'])) {
                $this->warn('Resumen de rechazos por código (sin PII):');
                foreach ($result['rejections_by_reason'] as $code => $cnt) {
                    $this->line("  - {$code}: {$cnt}");
                }
            }

            $parity = $result['parity'] ?? [];
            if (! empty($parity)) {
                $this->info('Verificación de paridad (origen activo vs destino):');
                $this->table(
                    ['Indicador', 'Origen (production_readonly)', 'Destino (escarperu_control)'],
                    [
                        ['Cuentas activas', $parity['source_active_accounts'] ?? 0, $parity['target_active_accounts'] ?? 0],
                        ['Deuda capital activa', $parity['source_active_capital'] ?? 0, $parity['target_active_capital'] ?? 0],
                        ['Deuda total activa', $parity['source_active_total_debt'] ?? 0, $parity['target_active_total_debt'] ?? 0],
                        ['Gestiones totales', $parity['source_interactions_total'] ?? 0, $parity['target_interactions_total'] ?? 0],
                    ]
                );
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Error durante la importación ETL: '.$e->getMessage());

            return self::FAILURE;
        }
    }
}
