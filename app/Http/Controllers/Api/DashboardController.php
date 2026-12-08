<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AssignmentPeriod;
use App\Models\Client;
use App\Services\AdvisorScopeGuard;
use App\Support\OfficialTypificationCatalog;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Dashboard operativo optimizado mediante agregaciones SQL puras (COUNT, COUNT DISTINCT,
 * SUM, GROUP BY, subconsultas e índices). Nunca carga colecciones completas en memoria PHP.
 *
 * Fórmula oficial de contactabilidad:
 *   contactabilityPercent = totalInteractions > 0 ? round((effectiveContactCount / totalInteractions) * 100, 1) : 0.0
 */
class DashboardController extends Controller
{
    public function kpis(Request $request): JsonResponse
    {
        if ($denied = AdvisorScopeGuard::denyIfUnauthorized($request->user())) {
            return $denied;
        }
        if (! app()->environment('production')) {
            return $this->computeKpis($request);
        }
        $filters = $request->query();
        ksort($filters);
        $key = 'dashboard:v2:'.hash('sha256', json_encode([
            config('database.default'), config('escall.data_source'),
            $request->user()->id, $request->user()->role_id, $request->user()->advisor_id,
            now('America/Lima')->toDateString(), $filters,
        ]));
        $payload = Cache::remember($key, 15, fn () => $this->computeKpis($request)->getData(true));

        return response()->json($payload);
    }

    protected function computeKpis(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($denied = AdvisorScopeGuard::denyIfUnauthorized($user)) {
            return $denied;
        }

        $isAdvisor = $user->isAdvisor();
        $advisorId = $isAdvisor ? $user->advisor_id : $request->query('advisor_id');
        if ($advisorId === 'todos' || $advisorId === 'ALL' || $advisorId === '') {
            $advisorId = null;
        }

        $portfolioId = $request->query('portfolio_id');
        if ($portfolioId === 'todos' || $portfolioId === 'ALL' || $portfolioId === '') {
            $portfolioId = null;
        }

        $includeDemo = ! app()->environment('production')
            && ($request->has('include_demo')
                ? $request->boolean('include_demo')
                : ! Client::where('is_demo', false)->exists());

        // Catálogo real de períodos disponibles
        $availablePeriods = AssignmentPeriod::orderByDesc('code')
            ->get(['id', 'code', 'name', 'start_date', 'end_date', 'is_active'])
            ->map(fn (AssignmentPeriod $p) => [
                'id' => (string) $p->id,
                'code' => $p->code,
                'name' => $p->name,
                'isActive' => (bool) $p->is_active,
            ])->values()->all();

        // Resolución dinámica del período (sin hardcodear 202611 ni ampliar silenciosamente si no existe)
        $requestedPeriod = $request->query('period');
        $period = null;
        $periodNotFound = false;

        if ($requestedPeriod === 'todos' || $requestedPeriod === 'ALL') {
            $period = null;
        } elseif ($requestedPeriod !== null && $requestedPeriod !== '') {
            $period = AssignmentPeriod::where('code', trim((string) $requestedPeriod))->first();
            if (! $period) {
                $periodNotFound = true;
            }
        } else {
            if (! $includeDemo) {
                $period = AssignmentPeriod::where('is_active', true)
                    ->whereExists(function ($q) {
                        $q->select(DB::raw(1))
                            ->from('assignments as asg')
                            ->join('client_accounts as ca', 'ca.id', '=', 'asg.client_account_id')
                            ->whereColumn('asg.assignment_period_id', 'assignment_periods.id')
                            ->where('ca.is_demo', false);
                    })
                    ->orderByDesc('code')
                    ->first();
            }
            $period = $period
                ?? AssignmentPeriod::where('is_active', true)->orderByDesc('code')->first()
                ?? AssignmentPeriod::orderByDesc('code')->first();
        }

        $periodId = $period?->id;

        $from = $request->query('from');
        $to = $request->query('to');
        $fromDt = null;
        $toDt = null;

        if ($from) {
            try {
                $fromDt = Carbon::parse((string) $from)->startOfDay()->toDateTimeString();
            } catch (\Throwable) {
            }
        } elseif ($period) {
            $fromDt = Carbon::parse($period->start_date)->startOfDay()->toDateTimeString();
        }

        if ($to) {
            try {
                $toDt = Carbon::parse((string) $to)->endOfDay()->toDateTimeString();
            } catch (\Throwable) {
            }
        } elseif ($period) {
            $toDt = Carbon::parse($period->end_date)->endOfDay()->toDateTimeString();
        }

        // Si se solicitó un período explícito que no existe, devolver respuesta vacía controlada (nunca todo el histórico)
        if ($periodNotFound) {
            return response()->json([
                'data' => $this->emptyDashboardPayload((string) $requestedPeriod, true, $availablePeriods),
            ]);
        }

        // 1. Clientes registrados totales (distinto de clientes asignados)
        $registeredClientsQuery = DB::table('clients');
        if (! $includeDemo) {
            $registeredClientsQuery->where('is_demo', false);
        }
        $totalRegisteredClients = (int) $registeredClientsQuery->count();

        // 2. Clientes asignados, cuentas asignadas y deuda asignada mediante SQL puro (sin pluck)
        $assignedAccountsBase = DB::table('client_accounts as ca')
            ->join('clients as c', 'c.id', '=', 'ca.client_id')
            ->whereExists(function ($sub) use ($periodId, $advisorId, $includeDemo) {
                $sub->select(DB::raw(1))
                    ->from('assignments as asg')
                    ->whereColumn('asg.client_account_id', 'ca.id');
                if ($periodId) {
                    $sub->where('asg.assignment_period_id', $periodId);
                }
                if ($advisorId) {
                    $sub->where('asg.advisor_id', $advisorId);
                }
                if (! $includeDemo) {
                    $sub->where('asg.is_demo', false);
                }
            });

        if (! $includeDemo) {
            $assignedAccountsBase->where('ca.is_demo', false)->where('c.is_demo', false);
        }
        if ($portfolioId) {
            $assignedAccountsBase->where('ca.portfolio_id', $portfolioId);
        }

        $accAgg = (clone $assignedAccountsBase)
            ->selectRaw('COUNT(DISTINCT ca.client_id) AS assigned_clients, COUNT(*) AS assigned_accounts, COALESCE(SUM(ca.total_debt), 0) AS total_debt')
            ->first();

        $totalAssignedCustomers = (int) ($accAgg->assigned_clients ?? 0);
        $totalAssignedAccounts = (int) ($accAgg->assigned_accounts ?? 0);
        $totalDebtAssigned = round((float) ($accAgg->total_debt ?? 0), 2);

        // 3. Gestiones y desglose por los 3 tipos de contacto oficiales en una sola consulta SQL
        $interactionsBase = DB::table('interactions as i')
            ->where('i.is_valid', true);
        if (! $includeDemo) {
            $interactionsBase->where('i.is_demo', false);
        }
        if ($advisorId) {
            $interactionsBase->where('i.advisor_id', $advisorId);
        }
        if ($portfolioId) {
            $interactionsBase->where('i.portfolio_id', $portfolioId);
        }
        if ($fromDt) {
            $interactionsBase->where('i.managed_at', '>=', $fromDt);
        }
        if ($toDt) {
            $interactionsBase->where('i.managed_at', '<=', $toDt);
        }

        $intAgg = (clone $interactionsBase)
            ->leftJoin('contact_results as cr', 'cr.id', '=', 'i.contact_result_id')
            ->leftJoin('contact_groups as cg', 'cg.id', '=', 'cr.contact_group_id')
            ->selectRaw("
                COUNT(*) AS total_interactions,
                SUM(CASE WHEN i.client_id IS NOT NULL THEN 1 ELSE 0 END) AS linked_count,
                SUM(CASE WHEN i.client_id IS NULL THEN 1 ELSE 0 END) AS unlinked_count,
                SUM(CASE WHEN cr.official_contact_type = 'CONTACTO EFECTIVO' OR (cr.official_contact_type IS NULL AND cg.code = 'CD') THEN 1 ELSE 0 END) AS effective_count,
                SUM(CASE WHEN cr.official_contact_type = 'CONTACTO NO EFECTIVO' OR (cr.official_contact_type IS NULL AND cg.code = 'CI') THEN 1 ELSE 0 END) AS non_effective_count,
                SUM(CASE WHEN cr.official_contact_type = 'NO CONTACTO' OR (cr.official_contact_type IS NULL AND cg.code IN ('NC', 'IL')) THEN 1 ELSE 0 END) AS no_contact_count,
                SUM(CASE WHEN cg.code = 'IL' AND cr.official_contact_type IS NULL THEN 1 ELSE 0 END) AS legacy_il_count
            ")
            ->first();

        $totalInteractions = (int) ($intAgg->total_interactions ?? 0);
        $linkedCount = (int) ($intAgg->linked_count ?? 0);
        $unlinkedCount = (int) ($intAgg->unlinked_count ?? 0);
        $effectiveCount = (int) ($intAgg->effective_count ?? 0);
        $nonEffectiveCount = (int) ($intAgg->non_effective_count ?? 0);
        $noContactCount = (int) ($intAgg->no_contact_count ?? 0);

        // 4. Clientes gestionados estrictamente dentro del universo asignado (nunca inflado por clientes históricos)
        $managedQuery = (clone $interactionsBase)
            ->whereNotNull('i.client_id');

        if ($totalAssignedCustomers > 0) {
            $managedQuery->whereIn('i.client_id', function ($sub) use ($periodId, $advisorId, $portfolioId, $includeDemo) {
                $sub->select('ca2.client_id')
                    ->from('client_accounts as ca2')
                    ->join('assignments as asg2', 'asg2.client_account_id', '=', 'ca2.id');
                if ($periodId) {
                    $sub->where('asg2.assignment_period_id', $periodId);
                }
                if ($advisorId) {
                    $sub->where('asg2.advisor_id', $advisorId);
                }
                if ($portfolioId) {
                    $sub->where('ca2.portfolio_id', $portfolioId);
                }
                if (! $includeDemo) {
                    $sub->where('ca2.is_demo', false)->where('asg2.is_demo', false);
                }
            });
        }

        $managedCustomers = (int) $managedQuery->distinct('i.client_id')->count('i.client_id');
        $unmanagedCustomers = max(0, $totalAssignedCustomers - $managedCustomers);

        $coveragePercent = $totalAssignedCustomers > 0
            ? round(($managedCustomers / $totalAssignedCustomers) * 100, 1)
            : 0.0;

        $intensity = $managedCustomers > 0
            ? round($totalInteractions / $managedCustomers, 2)
            : 0.0;

        $contactabilityPercent = $totalInteractions > 0
            ? round(($effectiveCount / $totalInteractions) * 100, 1)
            : 0.0;

        $effectivePercent = $contactabilityPercent;
        $nonEffectivePercent = $totalInteractions > 0 ? round(($nonEffectiveCount / $totalInteractions) * 100, 1) : 0.0;
        $noContactPercent = $totalInteractions > 0 ? round(($noContactCount / $totalInteractions) * 100, 1) : 0.0;

        // 5. Promesas de pago (SQL puro)
        $promisesBase = DB::table('payment_promises as pp');
        if (! $includeDemo) {
            $promisesBase->where('pp.is_demo', false);
        }
        if ($advisorId) {
            $promisesBase->where('pp.advisor_id', $advisorId);
        }
        if ($portfolioId) {
            $promisesBase->where('pp.portfolio_id', $portfolioId);
        }
        if ($fromDt) {
            $promisesBase->where('pp.promise_date', '>=', substr($fromDt, 0, 10));
        }
        if ($toDt) {
            $promisesBase->where('pp.promise_date', '<=', substr($toDt, 0, 10));
        }

        $pdpAgg = (clone $promisesBase)
            ->selectRaw("
                COUNT(*) AS cnt,
                COALESCE(SUM(pp.amount), 0) AS total_amount,
                SUM(CASE WHEN pp.status = 'cumplida' THEN 1 ELSE 0 END) AS complied_cnt,
                COALESCE(SUM(CASE WHEN pp.status = 'cumplida' THEN COALESCE(pp.fulfilled_amount, pp.amount) ELSE 0 END), 0) AS complied_amount,
                SUM(CASE WHEN pp.status = 'pendiente' THEN 1 ELSE 0 END) AS pending_cnt,
                SUM(CASE WHEN pp.status = 'vence_hoy' THEN 1 ELSE 0 END) AS due_today_cnt,
                SUM(CASE WHEN pp.status = 'vencida' THEN 1 ELSE 0 END) AS overdue_cnt,
                SUM(CASE WHEN pp.status = 'parcialmente_cumplida' THEN 1 ELSE 0 END) AS partial_cnt,
                SUM(CASE WHEN pp.status = 'anulada' THEN 1 ELSE 0 END) AS cancelled_cnt
            ")
            ->first();

        $pdpCount = (int) ($pdpAgg->cnt ?? 0);
        $pdpTotalAmount = round((float) ($pdpAgg->total_amount ?? 0), 2);
        $pdpCompliedCount = (int) ($pdpAgg->complied_cnt ?? 0);
        $pdpCompliedAmount = round((float) ($pdpAgg->complied_amount ?? 0), 2);
        $pdpComplianceRate = $pdpCount > 0 ? round(($pdpCompliedCount / $pdpCount) * 100, 1) : 0.0;

        $promiseStatusDistribution = [
            ['label' => 'Pendiente', 'value' => (int) ($pdpAgg->pending_cnt ?? 0), 'color' => '#0035C8'],
            ['label' => 'Vence hoy', 'value' => (int) ($pdpAgg->due_today_cnt ?? 0), 'color' => '#0284C7'],
            ['label' => 'Cumplida', 'value' => $pdpCompliedCount, 'color' => '#15803D'],
            ['label' => 'Parcial', 'value' => (int) ($pdpAgg->partial_cnt ?? 0), 'color' => '#D97706'],
            ['label' => 'Vencida', 'value' => (int) ($pdpAgg->overdue_cnt ?? 0), 'color' => '#DC2626'],
            ['label' => 'Anulada', 'value' => (int) ($pdpAgg->cancelled_cnt ?? 0), 'color' => '#64748B'],
        ];

        // 6. Pagos reales (SQL puro)
        $paymentsBase = DB::table('payments as pay');
        if (! $includeDemo) {
            $paymentsBase->where('pay.is_demo', false);
        }
        if ($advisorId) {
            $paymentsBase->where('pay.advisor_id', $advisorId);
        }
        if ($portfolioId) {
            $paymentsBase->where('pay.portfolio_id', $portfolioId);
        }
        if ($fromDt) {
            $paymentsBase->where('pay.payment_date', '>=', substr($fromDt, 0, 10));
        }
        if ($toDt) {
            $paymentsBase->where('pay.payment_date', '<=', substr($toDt, 0, 10));
        }

        $payAgg = (clone $paymentsBase)
            ->selectRaw('
                COUNT(*) AS cnt,
                COUNT(DISTINCT pay.client_id) AS unique_clients,
                COALESCE(SUM(pay.amount), 0) AS total_amount,
                SUM(CASE WHEN pay.reconciled = 1 THEN 1 ELSE 0 END) AS rec_cnt,
                COALESCE(SUM(CASE WHEN pay.reconciled = 1 THEN pay.amount ELSE 0 END), 0) AS rec_amount
            ')
            ->first();

        $paymentsCount = (int) ($payAgg->cnt ?? 0);
        $customersWithPayment = (int) ($payAgg->unique_clients ?? 0);
        $totalPaidAmount = round((float) ($payAgg->total_amount ?? 0), 2);
        $reconciledCount = (int) ($payAgg->rec_cnt ?? 0);
        $reconciledAmount = round((float) ($payAgg->rec_amount ?? 0), 2);

        // 7. Evolución diaria y mensual por SQL (compatible MySQL/MariaDB y SQLite)
        $driver = DB::connection()->getDriverName();
        $dateExpr = $driver === 'sqlite' ? "strftime('%Y-%m-%d', i.managed_at)" : 'DATE(i.managed_at)';
        $monthExpr = $driver === 'sqlite' ? "strftime('%Y-%m', i.managed_at)" : "DATE_FORMAT(i.managed_at, '%Y-%m')";
        $hourExpr = $driver === 'sqlite' ? "strftime('%H', i.managed_at)" : 'HOUR(i.managed_at)';

        $dailyEvolution = (clone $interactionsBase)
            ->selectRaw("{$dateExpr} AS day_label, COUNT(*) AS cnt")
            ->groupByRaw($dateExpr)
            ->orderByRaw($dateExpr)
            ->limit(31)
            ->get()
            ->map(fn ($r) => ['date' => (string) $r->day_label, 'count' => (int) $r->cnt])
            ->values()->all();

        $monthlyEvolution = (clone $interactionsBase)
            ->selectRaw("{$monthExpr} AS month_label, COUNT(*) AS cnt")
            ->groupByRaw($monthExpr)
            ->orderByRaw($monthExpr)
            ->limit(12)
            ->get()
            ->map(fn ($r) => ['month' => (string) $r->month_label, 'count' => (int) $r->cnt])
            ->values()->all();

        $hourlyEvolution = (clone $interactionsBase)
            ->selectRaw("{$hourExpr} AS hr, COUNT(*) AS cnt")
            ->groupByRaw($hourExpr)
            ->orderByRaw($hourExpr)
            ->get()
            ->map(fn ($r) => ['hour' => str_pad((string) (int) $r->hr, 2, '0', STR_PAD_LEFT).':00', 'count' => (int) $r->cnt])
            ->values()->all();

        // 8. Recaudación mensual (SQL)
        $payMonthExpr = $driver === 'sqlite' ? "strftime('%Y-%m', pay.payment_date)" : "DATE_FORMAT(pay.payment_date, '%Y-%m')";
        $monthlyPayments = (clone $paymentsBase)
            ->selectRaw("{$payMonthExpr} AS month_label, COUNT(*) AS cnt, COALESCE(SUM(pay.amount), 0) AS total_amount")
            ->groupByRaw($payMonthExpr)
            ->orderByRaw($payMonthExpr)
            ->limit(12)
            ->get()
            ->map(fn ($r) => [
                'month' => (string) $r->month_label,
                'count' => (int) $r->cnt,
                'amount' => round((float) $r->total_amount, 2),
            ])->values()->all();

        // 9. Distribución por tipificación (agrupada estrictamente por código oficial sin duplicados)
        $typificationDistribution = (clone $interactionsBase)
            ->leftJoin('contact_results as cr', 'cr.id', '=', 'i.contact_result_id')
            ->selectRaw("COALESCE(cr.code, 'SIN_COD') AS code, COALESCE(cr.name, 'Sin tipificar') AS label, cr.official_contact_type AS contact_type, cr.weight, COUNT(*) AS cnt")
            ->groupBy('cr.code', 'cr.name', 'cr.official_contact_type', 'cr.weight')
            ->orderByDesc('cnt')
            ->limit(10)
            ->get()
            ->map(fn ($r) => [
                'code' => (string) $r->code,
                'label' => (string) $r->label,
                'contactType' => $r->contact_type ?? OfficialTypificationCatalog::CONTACT_NONE,
                'weight' => $r->weight !== null ? (int) $r->weight : null,
                'count' => (int) $r->cnt,
            ])->values()->all();

        // 10. Ranking por asesor (únicamente cuando existe advisor_id identificado)
        $advisorRanking = (clone $interactionsBase)
            ->whereNotNull('i.advisor_id')
            ->join('advisors as adv', 'adv.id', '=', 'i.advisor_id')
            ->leftJoin('contact_results as cr', 'cr.id', '=', 'i.contact_result_id')
            ->leftJoin('contact_groups as cg', 'cg.id', '=', 'cr.contact_group_id')
            ->selectRaw("
                adv.id AS advisor_id,
                adv.name AS advisor_name,
                COUNT(*) AS interactions_count,
                SUM(CASE WHEN cr.official_contact_type = 'CONTACTO EFECTIVO' OR (cr.official_contact_type IS NULL AND cg.code = 'CD') THEN 1 ELSE 0 END) AS effective_count
            ")
            ->groupBy('adv.id', 'adv.name')
            ->orderByDesc('interactions_count')
            ->limit(10)
            ->get()
            ->map(fn ($r) => [
                'advisorId' => (string) $r->advisor_id,
                'advisorName' => (string) $r->advisor_name,
                'interactionsCount' => (int) $r->interactions_count,
                'effectiveCount' => (int) $r->effective_count,
                'contactabilityPercent' => (int) $r->interactions_count > 0
                    ? round(((int) $r->effective_count / (int) $r->interactions_count) * 100, 1)
                    : 0.0,
            ])->values()->all();

        // 11. Comparativo real por cartera (solo carteras activas, agregaciones SQL por cartera)
        $portfolioComparison = [];
        if (! $isAdvisor) {
            $portfoliosQuery = DB::table('portfolios')->where('active', true)->orderBy('name');
            if ($portfolioId) {
                $portfoliosQuery->where('id', $portfolioId);
            }
            if (! $includeDemo) {
                $portfoliosQuery->whereNotIn('code', ['CARTERA_A', 'CARTERA_B', 'CARTERA_C']);
            }
            $portfolios = $portfoliosQuery->get(['id', 'code', 'name']);

            // Agregación por cartera de cuentas y clientes asignados en UNA sola consulta SQL
            $accByPortfolio = (clone $assignedAccountsBase)
                ->selectRaw('ca.portfolio_id, COUNT(DISTINCT ca.client_id) AS clientes, COUNT(DISTINCT ca.id) AS cuentas, COALESCE(SUM(ca.total_debt), 0) AS deuda')
                ->groupBy('ca.portfolio_id')
                ->get()
                ->keyBy('portfolio_id');

            // Agregación por cartera de gestiones en UNA sola consulta SQL
            $intByPortfolio = (clone $interactionsBase)
                ->selectRaw('i.portfolio_id, COUNT(*) AS gestiones, COUNT(DISTINCT i.client_id) AS gestionados, SUM(CASE WHEN i.client_id IS NOT NULL THEN 1 ELSE 0 END) AS vinculadas, SUM(CASE WHEN i.client_id IS NULL THEN 1 ELSE 0 END) AS pendientes')
                ->groupBy('i.portfolio_id')
                ->get()
                ->keyBy('portfolio_id');

            // Agregación por cartera de promesas en UNA sola consulta SQL
            $pdpByPortfolio = (clone $promisesBase)
                ->selectRaw('pp.portfolio_id, COUNT(*) AS promesas')
                ->groupBy('pp.portfolio_id')
                ->get()
                ->keyBy('portfolio_id');

            foreach ($portfolios as $p) {
                $accRow = $accByPortfolio[$p->id] ?? null;
                $intRow = $intByPortfolio[$p->id] ?? null;
                $pdpRow = $pdpByPortfolio[$p->id] ?? null;

                $pCustCount = (int) ($accRow->clientes ?? 0);
                $pAccCount = (int) ($accRow->cuentas ?? 0);
                $pDebt = round((float) ($accRow->deuda ?? 0), 2);
                $pInts = (int) ($intRow->gestiones ?? 0);
                $pManaged = (int) ($intRow->gestionados ?? 0);
                $pLinked = (int) ($intRow->vinculadas ?? 0);
                $pPending = (int) ($intRow->pendientes ?? 0);
                $pProm = (int) ($pdpRow->promesas ?? 0);
                $pCov = $pCustCount > 0 ? round((min($pManaged, $pCustCount) / $pCustCount) * 100, 1) : 0.0;

                $portfolioComparison[] = [
                    'id' => (string) $p->id,
                    'name' => (string) $p->name,
                    'fullName' => (string) $p->name,
                    'asignados' => $pCustCount,
                    'clientes' => $pCustCount,
                    'cuentas' => $pAccCount,
                    'asignaciones' => $pAccCount,
                    'deuda' => $pDebt,
                    'gestiones' => $pInts,
                    'totalGestiones' => $pInts,
                    'gestionados' => $pManaged,
                    'vinculadas' => $pLinked,
                    'pendientes' => $pPending,
                    'promesas' => $pProm,
                    'cobertura' => $pCov,
                    'estado' => $pCustCount > 0 ? ($pPending === 0 ? 'VALIDADO' : 'PRELIMINAR') : 'SIN_ASIGNACION',
                ];
            }
        }

        return response()->json([
            'data' => [
                'selectedPeriod' => $period?->code ?? 'todos',
                'periodNotFound' => false,
                'availablePeriods' => $availablePeriods,
                'totalRegisteredClients' => $totalRegisteredClients,
                'totalAssignedCustomers' => $totalAssignedCustomers,
                'totalAssignedAccounts' => $totalAssignedAccounts,
                'totalDebtAssigned' => $totalDebtAssigned,
                'managedCustomers' => $managedCustomers,
                'unmanagedCustomers' => $unmanagedCustomers,
                'totalInteractions' => $totalInteractions,
                'coveragePercent' => $coveragePercent,
                'intensity' => $intensity,
                'contactabilityPercent' => $contactabilityPercent,
                'contactabilityFormula' => 'CONTACTO EFECTIVO / TOTAL GESTIONES * 100',
                'effectiveContactCount' => $effectiveCount,
                'nonEffectiveContactCount' => $nonEffectiveCount,
                'noContactCount' => $noContactCount,
                'effectiveContactPercent' => $effectivePercent,
                'nonEffectiveContactPercent' => $nonEffectivePercent,
                'noContactPercent' => $noContactPercent,
                // Alias de compatibilidad heredados
                'cdCount' => $effectiveCount,
                'ciCount' => $nonEffectiveCount,
                'ilCount' => (int) ($intAgg->legacy_il_count ?? 0),
                'ncCount' => $noContactCount,
                'cdPercent' => $effectivePercent,
                'ciPercent' => $nonEffectivePercent,
                'ilPercent' => 0.0,
                'ncPercent' => $noContactPercent,
                'pdpCount' => $pdpCount,
                'pdpTotalAmount' => $pdpTotalAmount,
                'pdpCompliedCount' => $pdpCompliedCount,
                'pdpCompliedAmount' => $pdpCompliedAmount,
                'pdpComplianceRate' => $pdpComplianceRate,
                'promiseStatusDistribution' => $promiseStatusDistribution,
                'paymentsCount' => $paymentsCount,
                'customersWithPayment' => $customersWithPayment,
                'totalPaidAmount' => $totalPaidAmount,
                'reconciledPaymentsCount' => $reconciledCount,
                'reconciledPaymentsAmount' => $reconciledAmount,
                'hourlyEvolution' => $hourlyEvolution,
                'dailyEvolution' => $dailyEvolution,
                'monthlyEvolution' => $monthlyEvolution,
                'monthlyPayments' => $monthlyPayments,
                'typificationDistribution' => $typificationDistribution,
                'advisorRanking' => $advisorRanking,
                'portfolioComparison' => $portfolioComparison,
                'metadata' => [
                    'isAssignmentDefinitive' => ($totalAssignedCustomers > 0 && $unlinkedCount === 0),
                    'unlinkedInteractionsCount' => $unlinkedCount,
                    'linkedInteractionsCount' => $linkedCount,
                    'preliminaryNotice' => $unlinkedCount > 0
                        ? "Existen {$unlinkedCount} gestiones sin vincular a clientes registrados."
                        : null,
                ],
            ],
        ]);
    }

    protected function emptyDashboardPayload(string $selectedPeriod, bool $periodNotFound, array $availablePeriods): array
    {
        return [
            'selectedPeriod' => $selectedPeriod,
            'periodNotFound' => $periodNotFound,
            'availablePeriods' => $availablePeriods,
            'totalRegisteredClients' => 0,
            'totalAssignedCustomers' => 0,
            'totalAssignedAccounts' => 0,
            'totalDebtAssigned' => 0,
            'managedCustomers' => 0,
            'unmanagedCustomers' => 0,
            'totalInteractions' => 0,
            'coveragePercent' => 0.0,
            'intensity' => 0.0,
            'contactabilityPercent' => 0.0,
            'contactabilityFormula' => 'CONTACTO EFECTIVO / TOTAL GESTIONES * 100',
            'effectiveContactCount' => 0,
            'nonEffectiveContactCount' => 0,
            'noContactCount' => 0,
            'effectiveContactPercent' => 0.0,
            'nonEffectiveContactPercent' => 0.0,
            'noContactPercent' => 0.0,
            'cdCount' => 0,
            'ciCount' => 0,
            'ilCount' => 0,
            'ncCount' => 0,
            'cdPercent' => 0.0,
            'ciPercent' => 0.0,
            'ilPercent' => 0.0,
            'ncPercent' => 0.0,
            'pdpCount' => 0,
            'pdpTotalAmount' => 0,
            'pdpCompliedCount' => 0,
            'pdpCompliedAmount' => 0,
            'pdpComplianceRate' => 0.0,
            'promiseStatusDistribution' => [],
            'paymentsCount' => 0,
            'customersWithPayment' => 0,
            'totalPaidAmount' => 0,
            'reconciledPaymentsCount' => 0,
            'reconciledPaymentsAmount' => 0,
            'hourlyEvolution' => [],
            'dailyEvolution' => [],
            'monthlyEvolution' => [],
            'monthlyPayments' => [],
            'typificationDistribution' => [],
            'advisorRanking' => [],
            'portfolioComparison' => [],
            'metadata' => [
                'isAssignmentDefinitive' => false,
                'unlinkedInteractionsCount' => 0,
                'linkedInteractionsCount' => 0,
                'preliminaryNotice' => "El período solicitado ({$selectedPeriod}) no existe en asignaciones.",
            ],
        ];
    }
}
