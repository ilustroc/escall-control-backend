<?php

namespace App\Services;

use App\Models\FileImport;
use App\Models\OperationalAlert;
use App\Models\SyncCursor;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class AlertService
{
    /**
     * Evalúa el estado operacional real del sistema mediante consultas SQL eficientes
     * y genera/actualiza las alertas operativas de negocio (sin is_demo).
     *
     * @return array<string, int> Conteo de alertas generadas/actualizadas por código
     */
    public function refreshOperationalAlerts(): array
    {
        $now = Carbon::now('America/Lima');
        $today = $now->toDateString();
        $in3Days = $now->copy()->addDays(3)->toDateString();
        $generated = [];

        // 1. Clientes asignados sin gestión en el periodo activo
        $latestPeriod = DB::table('assignment_periods')
            ->where('is_active', true)
            ->orderByDesc('code')
            ->first(['id', 'code', 'start_date', 'end_date']);

        if ($latestPeriod) {
            $periodStart = Carbon::parse($latestPeriod->start_date)->startOfDay()->toDateTimeString();
            $periodEnd = Carbon::parse($latestPeriod->end_date)->endOfDay()->toDateTimeString();

            $unmanagedClients = (int) DB::table('assignments as asg')
                ->join('client_accounts as ca', 'ca.id', '=', 'asg.client_account_id')
                ->join('clients as c', 'c.id', '=', 'ca.client_id')
                ->where('asg.assignment_period_id', $latestPeriod->id)
                ->where('asg.is_demo', false)
                ->where('ca.is_demo', false)
                ->where('c.is_demo', false)
                ->whereNotExists(function ($sub) use ($periodStart, $periodEnd) {
                    $sub->select(DB::raw(1))
                        ->from('interactions as i')
                        ->whereColumn('i.client_id', 'c.id')
                        ->where('i.is_demo', false)
                        ->where('i.is_valid', true)
                        ->whereBetween('i.managed_at', [$periodStart, $periodEnd]);
                })
                ->selectRaw('COUNT(DISTINCT c.id) AS cnt')
                ->value('cnt');

            if ($unmanagedClients > 0) {
                $this->upsertAlert(
                    code: 'CLIENTS_UNMANAGED_ACTIVE',
                    advisorId: null,
                    title: "Clientes sin gestión en el periodo {$latestPeriod->code}",
                    description: "Existen {$unmanagedClients} titular(es) asignados en el periodo {$latestPeriod->code} sin gestión registrada dentro del mes.",
                    severity: $unmanagedClients > 1000 ? OperationalAlert::SEVERITY_DANGER : OperationalAlert::SEVERITY_WARNING,
                    category: 'cobertura',
                    count: $unmanagedClients,
                    targetRoute: '/clientes'
                );
                $generated['CLIENTS_UNMANAGED_ACTIVE'] = $unmanagedClients;
            }
        }

        // 2. Promesas por vencer (hoy y próximos 3 días)
        $dueSoonCount = (int) DB::table('payment_promises')
            ->where('is_demo', false)
            ->whereIn('status', ['pendiente', 'vence_hoy', 'parcial', 'parcialmente_cumplida'])
            ->whereBetween('promise_date', [$today, $in3Days])
            ->count();

        if ($dueSoonCount > 0) {
            $this->upsertAlert(
                code: 'PROMISES_DUE_SOON',
                advisorId: null,
                title: 'Promesas de pago próximas a vencer',
                description: "Hay {$dueSoonCount} promesa(s) de pago con vencimiento entre hoy y los próximos 3 días.",
                severity: OperationalAlert::SEVERITY_WARNING,
                category: 'promesas',
                count: $dueSoonCount,
                targetRoute: '/promesas'
            );
            $generated['PROMISES_DUE_SOON'] = $dueSoonCount;
        }

        // 3. Promesas vencidas o incumplidas
        $overdueCount = (int) DB::table('payment_promises')
            ->where('is_demo', false)
            ->where(function ($q) use ($today) {
                $q->whereIn('status', ['vencida', 'incumplida'])
                  ->orWhere(function ($q2) use ($today) {
                      $q2->whereIn('status', ['pendiente', 'vence_hoy'])
                         ->where('promise_date', '<', $today);
                  });
            })
            ->count();

        if ($overdueCount > 0) {
            $this->upsertAlert(
                code: 'PROMISES_OVERDUE',
                advisorId: null,
                title: 'Promesas de pago vencidas o incumplidas',
                description: "Se detectaron {$overdueCount} promesa(s) de pago vencidas o incumplidas que requieren seguimiento inmediato.",
                severity: OperationalAlert::SEVERITY_DANGER,
                category: 'promesas',
                count: $overdueCount,
                targetRoute: '/promesas'
            );
            $generated['PROMISES_OVERDUE'] = $overdueCount;
        }

        // 4. Múltiples intentos fallidos (NOC / ILC / GRB >= 3 por cliente)
        $multiNoContact = (int) DB::table(function ($sub) {
            $sub->from('interactions as i')
                ->join('contact_results as cr', 'cr.id', '=', 'i.contact_result_id')
                ->where('i.is_demo', false)
                ->where('i.is_valid', true)
                ->whereNotNull('i.client_id')
                ->where(function ($q) {
                    $q->whereIn('cr.code', ['NOC', 'ILC', 'GRB'])
                      ->orWhere('cr.official_contact_type', 'NO CONTACTO');
                })
                ->selectRaw('i.client_id, COUNT(*) AS attempts')
                ->groupBy('i.client_id')
                ->havingRaw('COUNT(*) >= 3');
        }, 'multi_nc')->count();

        if ($multiNoContact > 0) {
            $this->upsertAlert(
                code: 'MULTI_NO_CONTACT_ATTEMPTS',
                advisorId: null,
                title: 'Múltiples intentos sin contacto (NOC / ILC / GRB)',
                description: "{$multiNoContact} titular(es) acumulan 3 o más intentos sin contacto efectivo; se recomienda enriquecimiento telefónico o cambio de horario.",
                severity: OperationalAlert::SEVERITY_WARNING,
                category: 'contactabilidad',
                count: $multiNoContact,
                targetRoute: '/gestiones'
            );
            $generated['MULTI_NO_CONTACT_ATTEMPTS'] = $multiNoContact;
        }

        // 5. Clientes con saldo relevante (>= S/ 500) y sin contacto efectivo
        $highDebtNoContact = (int) DB::table('client_accounts as ca')
            ->join('clients as c', 'c.id', '=', 'ca.client_id')
            ->where('ca.is_demo', false)
            ->where('c.is_demo', false)
            ->where('ca.total_debt', '>=', 500)
            ->whereNotExists(function ($sub) {
                $sub->select(DB::raw(1))
                    ->from('interactions as i')
                    ->join('contact_results as cr', 'cr.id', '=', 'i.contact_result_id')
                    ->whereColumn('i.client_id', 'c.id')
                    ->where('i.is_demo', false)
                    ->where('i.is_valid', true)
                    ->where('cr.official_contact_type', 'CONTACTO EFECTIVO');
            })
            ->selectRaw('COUNT(DISTINCT c.id) AS cnt')
            ->value('cnt');

        if ($highDebtNoContact > 0) {
            $this->upsertAlert(
                code: 'HIGH_DEBT_NO_EFFECTIVE_CONTACT',
                advisorId: null,
                title: 'Titulares con saldo relevante sin contacto efectivo',
                description: "{$highDebtNoContact} cliente(s) con deuda asignada mayor o igual a S/ 500 no registran ningún contacto efectivo.",
                severity: OperationalAlert::SEVERITY_DANGER,
                category: 'cartera',
                count: $highDebtNoContact,
                targetRoute: '/clientes'
            );
            $generated['HIGH_DEBT_NO_EFFECTIVE_CONTACT'] = $highDebtNoContact;
        }

        // 6. Promesas cumplibles pendientes de conciliar pago
        $pendingPaymentPromises = (int) DB::table('payment_promises as pp')
            ->where('pp.is_demo', false)
            ->whereIn('pp.status', ['pendiente', 'vence_hoy', 'parcial', 'parcialmente_cumplida'])
            ->whereNotExists(function ($sub) {
                $sub->select(DB::raw(1))
                    ->from('payment_reconciliations as pr')
                    ->whereColumn('pr.payment_promise_id', 'pp.id');
            })
            ->count();

        if ($pendingPaymentPromises > 0) {
            $this->upsertAlert(
                code: 'PROMISES_PENDING_PAYMENT',
                advisorId: null,
                title: 'Promesas cumplibles sin pago conciliado',
                description: "Existen {$pendingPaymentPromises} promesa(s) activas pendientes de registro o conciliación bancaria de pago.",
                severity: OperationalAlert::SEVERITY_INFO,
                category: 'pagos',
                count: $pendingPaymentPromises,
                targetRoute: '/pagos'
            );
            $generated['PROMISES_PENDING_PAYMENT'] = $pendingPaymentPromises;
        }

        // 7. Sincronización retrasada (solo si hay cursor con fallos consecutivos)
        $cursor = SyncCursor::where('source_name', 'sp_gestiones')->first();
        if ($cursor && $cursor->consecutive_failures > 0) {
            $this->upsertAlert(
                code: 'SYNC_DELAYED_OR_FAILED',
                advisorId: null,
                title: 'Incidencia en sincronización automática',
                description: "El proceso ESCALL.sp_gestiones reportó {$cursor->consecutive_failures} fallo(s) consecutivo(s).",
                severity: OperationalAlert::SEVERITY_DANGER,
                category: 'sincronizacion',
                count: $cursor->consecutive_failures,
                targetRoute: '/centro-control'
            );
            $generated['SYNC_DELAYED_OR_FAILED'] = $cursor->consecutive_failures;
        }

        // 8. Lotes importados con observaciones
        $observedImports = FileImport::where('status', FileImport::STATUS_OBSERVED)->count();
        if ($observedImports > 0) {
            $this->upsertAlert(
                code: 'IMPORTS_OBSERVED_PENDING',
                advisorId: null,
                title: 'Archivos importados con observaciones',
                description: "Se registran {$observedImports} lote(s) con filas observadas pendientes de revisión.",
                severity: OperationalAlert::SEVERITY_WARNING,
                category: 'calidad',
                count: $observedImports,
                targetRoute: '/historial-importaciones'
            );
            $generated['IMPORTS_OBSERVED_PENDING'] = $observedImports;
        }

        return $generated;
    }

    private function upsertAlert(
        string $code,
        ?int $advisorId,
        string $title,
        string $description,
        string $severity,
        string $category,
        int $count,
        string $targetRoute
    ): void {
        $existing = OperationalAlert::where('code', $code)
            ->where('advisor_id', $advisorId)
            ->first();

        if ($existing) {
            $existing->update([
                'title' => $title,
                'description' => $description,
                'severity' => $severity,
                'category' => $category,
                'count' => $count,
                'target_route' => $targetRoute,
                'is_demo' => false,
            ]);
            return;
        }

        OperationalAlert::create([
            'code' => $code,
            'advisor_id' => $advisorId,
            'title' => $title,
            'description' => $description,
            'severity' => $severity,
            'category' => $category,
            'count' => $count,
            'target_route' => $targetRoute,
            'is_acknowledged' => false,
            'is_demo' => false,
        ]);
    }
}
