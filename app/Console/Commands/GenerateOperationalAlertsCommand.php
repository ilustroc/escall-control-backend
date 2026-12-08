<?php

namespace App\Console\Commands;

use App\Services\AlertService;
use Illuminate\Console\Command;

class GenerateOperationalAlertsCommand extends Command
{
    protected $signature = 'escall:generate-operational-alerts';

    protected $description = 'Evalúa las reglas de negocio operativas y genera/actualiza las alertas activas en ESCALL Control.';

    public function handle(AlertService $alertService): int
    {
        $counts = $alertService->refreshOperationalAlerts();

        if (empty($counts)) {
            $this->info('No se detectaron alertas operativas activas con los datos actuales.');
            return self::SUCCESS;
        }

        $rows = [];
        foreach ($counts as $code => $count) {
            $rows[] = [$code, number_format($count)];
        }

        $this->table(['Regla / Código de Alerta', 'Registros detectados'], $rows);
        $this->info('Total de tipos de alerta generados/actualizados: ' . count($counts));

        return self::SUCCESS;
    }
}
