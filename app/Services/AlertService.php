<?php

namespace App\Services;

use App\Models\Advisor;
use App\Models\Client;
use App\Models\FileImport;
use App\Models\Interaction;
use App\Models\OperationalAlert;
use App\Models\PaymentPromise;
use App\Models\SyncCursor;
use App\Models\SystemParameter;
use Carbon\Carbon;

class AlertService
{
    /**
     * Evalúa el estado operacional del sistema y genera/actualiza las alertas activas.
     */
    public function refreshOperationalAlerts(): void
    {
        $now = Carbon::now('America/Lima');
        $today = $now->toDateString();

        // 1. Promesas que vencen hoy
        $advisors = Advisor::where('active', true)->get();
        foreach ($advisors as $advisor) {
            $pdpTodayCount = PaymentPromise::where('is_demo', false)
                ->where('advisor_id', $advisor->id)
                ->where('status', PaymentPromise::STATUS_VENCE_HOY)
                ->count();

            if ($pdpTodayCount > 0) {
                OperationalAlert::updateOrCreate(
                    [
                        'code' => 'PDP_EXPIRING_TODAY_' . $advisor->id,
                        'advisor_id' => $advisor->id,
                    ],
                    [
                        'title' => 'Promesas con vencimiento hoy',
                        'description' => "Tienes {$pdpTodayCount} promesa(s) de pago con fecha de vencimiento hoy.",
                        'severity' => OperationalAlert::SEVERITY_WARNING,
                        'category' => 'pdp',
                        'count' => $pdpTodayCount,
                        'target_route' => '/promises?tab=vence_hoy',
                        'is_acknowledged' => false,
                        'is_demo' => false,
                    ]
                );
            }

            // 2. Clientes sin gestión
            $assignedCustIds = Client::where('is_demo', false)
                ->whereHas('accounts.assignments', function ($q) use ($advisor) {
                    $q->where('advisor_id', $advisor->id)->where('is_demo', false);
                })->pluck('id')->toArray();

            $managedCustIds = Interaction::where('is_demo', false)
                ->where('advisor_id', $advisor->id)
                ->where('is_valid', true)
                ->pluck('client_id')
                ->unique()
                ->toArray();

            $unmanagedCount = count(array_diff($assignedCustIds, $managedCustIds));
            if ($unmanagedCount > 0) {
                OperationalAlert::updateOrCreate(
                    [
                        'code' => 'CLIENTS_PENDING_' . $advisor->id,
                        'advisor_id' => $advisor->id,
                    ],
                    [
                        'title' => 'Clientes pendientes de gestión',
                        'description' => "Existen {$unmanagedCount} cliente(s) en tu cartera sin contacto registrado.",
                        'severity' => OperationalAlert::SEVERITY_INFO,
                        'category' => 'coverage',
                        'count' => $unmanagedCount,
                        'target_route' => '/clientes?status=sin_gestion',
                        'is_acknowledged' => false,
                    ]
                );
            }
        }

        // 3. Sincronización retrasada (Alerta general de calidad/sistema)
        $cursor = SyncCursor::where('source_name', 'sp_gestiones')->first();
        if ($cursor) {
            $isDelayed = $cursor->last_run_at
                ? Carbon::parse($cursor->last_run_at)->diffInMinutes($now) > 30
                : false;

            if ($isDelayed || $cursor->consecutive_failures > 0) {
                OperationalAlert::updateOrCreate(
                    ['code' => 'SYNC_DELAYED_OR_FAILED'],
                    [
                        'title' => 'Sincronización SP retrasada o fallida',
                        'description' => "El extractor ESCALL.sp_gestiones presenta retrasos o fallos consecutivos ({$cursor->consecutive_failures}).",
                        'severity' => OperationalAlert::SEVERITY_DANGER,
                        'category' => 'sync',
                        'count' => max(1, $cursor->consecutive_failures),
                        'target_route' => '/control-center',
                        'is_acknowledged' => false,
                        'advisor_id' => null,
                    ]
                );
            }
        }

        // 4. Lotes con observaciones
        $observedImports = FileImport::where('status', FileImport::STATUS_OBSERVED)->count();
        if ($observedImports > 0) {
            OperationalAlert::updateOrCreate(
                ['code' => 'IMPORTS_OBSERVED_PENDING'],
                [
                    'title' => 'Archivos importados con observaciones',
                    'description' => "Se registran {$observedImports} lote(s) con filas observadas pendientes de revisión en staging.",
                    'severity' => OperationalAlert::SEVERITY_WARNING,
                    'category' => 'quality',
                    'count' => $observedImports,
                    'target_route' => '/historial-cargas',
                    'is_acknowledged' => false,
                    'advisor_id' => null,
                ]
            );
        }
    }
}
