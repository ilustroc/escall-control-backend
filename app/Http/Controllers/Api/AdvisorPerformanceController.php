<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Advisor;
use App\Models\AssignmentPeriod;
use App\Models\Interaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdvisorPerformanceController extends Controller
{
    /**
     * Retorna las métricas de rendimiento por asesor mediante agregaciones SQL puras.
     * Si el usuario autenticado tiene rol asesor, únicamente puede consultar su propia fila.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $isAdvisor = $user->isAdvisor();

        $advisorsQuery = Advisor::query()->where('active', true);

        if ($isAdvisor) {
            $advisorsQuery->where('id', $user->advisor_id);
        } else {
            if ($advisorId = $request->query('advisor_id')) {
                if ($advisorId !== 'todos' && $advisorId !== 'ALL') {
                    $advisorsQuery->where('id', $advisorId);
                }
            }
        }

        if ($search = $request->query('search')) {
            $search = trim($search);
            $advisorsQuery->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('code', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $advisors = $advisorsQuery->orderBy('name')->get();
        if ($advisors->isEmpty()) {
            return response()->json(['data' => []]);
        }

        $advisorIds = $advisors->pluck('id')->all();

        // Periodo opcional: si se envía un código válido se filtra; si no, se consolida la operación real.
        $periodCode = $request->query('period');
        $periodId = null;
        if ($periodCode && $periodCode !== 'todos' && $periodCode !== 'ALL') {
            $periodId = AssignmentPeriod::where('code', $periodCode)->value('id');
        }

        $includeDemo = ! app()->environment('production')
            && ($request->has('include_demo')
                ? $request->boolean('include_demo')
                : ! Interaction::where('is_demo', false)->exists());

        // 1. Clientes asignados por asesor (SQL)
        $assignedQuery = DB::table('assignments as asg')
            ->join('client_accounts as ca', 'ca.id', '=', 'asg.client_account_id')
            ->whereIn('asg.advisor_id', $advisorIds);
        if (! $includeDemo) {
            $assignedQuery->where('asg.is_demo', false)->where('ca.is_demo', false);
        }
        if ($periodId) {
            $assignedQuery->where('asg.assignment_period_id', $periodId);
        }
        $assignedByAdv = $assignedQuery
            ->selectRaw('asg.advisor_id, COUNT(DISTINCT ca.client_id) AS assigned_clients')
            ->groupBy('asg.advisor_id')
            ->pluck('assigned_clients', 'advisor_id');

        // 2. Gestiones, clientes gestionados y 3 grupos oficiales de contacto por asesor (SQL)
        $intsQuery = DB::table('interactions as i')
            ->leftJoin('contact_results as cr', 'cr.id', '=', 'i.contact_result_id')
            ->leftJoin('contact_groups as cg', 'cg.id', '=', 'cr.contact_group_id')
            ->whereIn('i.advisor_id', $advisorIds)
            ->where('i.is_valid', true);
        if (! $includeDemo) {
            $intsQuery->where('i.is_demo', false);
        }
        if ($from = $request->query('from')) {
            $intsQuery->where('i.managed_at', '>=', $from . ' 00:00:00');
        }
        if ($to = $request->query('to')) {
            $intsQuery->where('i.managed_at', '<=', $to . ' 23:59:59');
        }

        $intsByAdv = $intsQuery
            ->selectRaw("
                i.advisor_id,
                COUNT(*) AS total_interactions,
                COUNT(DISTINCT i.client_id) AS managed_clients,
                SUM(CASE WHEN cr.official_contact_type = 'CONTACTO EFECTIVO' OR (cr.official_contact_type IS NULL AND cg.code = 'CD') THEN 1 ELSE 0 END) AS effective_cnt,
                SUM(CASE WHEN cr.official_contact_type = 'CONTACTO NO EFECTIVO' OR (cr.official_contact_type IS NULL AND cg.code = 'CI') THEN 1 ELSE 0 END) AS non_effective_cnt,
                SUM(CASE WHEN cr.official_contact_type = 'NO CONTACTO' OR (cr.official_contact_type IS NULL AND cg.code IN ('NC', 'IL')) THEN 1 ELSE 0 END) AS no_contact_cnt,
                SUM(CASE WHEN cg.code = 'IL' AND cr.official_contact_type IS NULL THEN 1 ELSE 0 END) AS il_cnt
            ")
            ->groupBy('i.advisor_id')
            ->get()
            ->keyBy('advisor_id');

        // 3. Cartera predominante por asesor (desde interacciones o asignaciones reales)
        $portfolioByAdv = DB::table('interactions as i')
            ->join('portfolios as p', 'p.id', '=', 'i.portfolio_id')
            ->whereIn('i.advisor_id', $advisorIds)
            ->when(! $includeDemo, fn ($q) => $q->where('i.is_demo', false))
            ->selectRaw('i.advisor_id, p.name AS portfolio_name, COUNT(*) AS cnt')
            ->groupBy('i.advisor_id', 'p.name')
            ->orderByDesc('cnt')
            ->get()
            ->unique('advisor_id')
            ->pluck('portfolio_name', 'advisor_id');

        // 4. Promesas de pago por asesor (SQL)
        $pdpQuery = DB::table('payment_promises as pp')
            ->whereIn('pp.advisor_id', $advisorIds);
        if (! $includeDemo) {
            $pdpQuery->where('pp.is_demo', false);
        }
        $pdpByAdv = $pdpQuery
            ->selectRaw('pp.advisor_id, COUNT(*) AS pdp_cnt, COALESCE(SUM(pp.amount), 0) AS pdp_amount')
            ->groupBy('pp.advisor_id')
            ->get()
            ->keyBy('advisor_id');

        // 5. Pagos por asesor (SQL)
        $payQuery = DB::table('payments as pay')
            ->whereIn('pay.advisor_id', $advisorIds);
        if (! $includeDemo) {
            $payQuery->where('pay.is_demo', false);
        }
        $payByAdv = $payQuery
            ->selectRaw('pay.advisor_id, COUNT(*) AS pay_cnt, COALESCE(SUM(pay.amount), 0) AS pay_amount')
            ->groupBy('pay.advisor_id')
            ->get()
            ->keyBy('advisor_id');

        $rows = [];
        foreach ($advisors as $adv) {
            $assignedCustomers = (int) ($assignedByAdv[$adv->id] ?? 0);
            $intRow = $intsByAdv[$adv->id] ?? null;
            $pdpRow = $pdpByAdv[$adv->id] ?? null;
            $payRow = $payByAdv[$adv->id] ?? null;

            $totalInteractions = (int) ($intRow->total_interactions ?? 0);
            $managedCustomers = (int) ($intRow->managed_clients ?? 0);
            $cd = (int) ($intRow->effective_cnt ?? 0);
            $ci = (int) ($intRow->non_effective_cnt ?? 0);
            $nc = (int) ($intRow->no_contact_cnt ?? 0);
            $il = (int) ($intRow->il_cnt ?? 0);

            // Si el asesor tiene clientes gestionados pero no asignaciones directas en el periodo, usar gestionados como base
            $effectiveBase = $assignedCustomers > 0 ? $assignedCustomers : $managedCustomers;
            $unmanagedCustomers = max(0, $assignedCustomers - $managedCustomers);
            $coveragePercent = $effectiveBase > 0
                ? round((min($managedCustomers, $effectiveBase) / $effectiveBase) * 100, 1)
                : 0.0;

            $intensity = $managedCustomers > 0
                ? round($totalInteractions / $managedCustomers, 2)
                : 0.0;

            $contactability = $totalInteractions > 0
                ? round(($cd / $totalInteractions) * 100, 1)
                : 0.0;

            $pdpCount = (int) ($pdpRow->pdp_cnt ?? 0);
            $pdpAmount = round((float) ($pdpRow->pdp_amount ?? 0), 2);
            $paymentsCount = (int) ($payRow->pay_cnt ?? 0);
            $paymentAmount = round((float) ($payRow->pay_amount ?? 0), 2);

            $portfolioName = (string) ($portfolioByAdv[$adv->id] ?? $adv->portfolio_name ?? 'Operación general');
            if (stripos($portfolioName, 'DEMO') !== false || preg_match('/^CARTERA [ABC]$/i', trim($portfolioName))) {
                $portfolioName = (string) ($portfolioByAdv[$adv->id] ?? 'Operación general');
            }

            $productivityScore = min(100, round(($coveragePercent * 0.4) + ($contactability * 0.4) + (min($pdpCount, 20) * 1.0), 1));

            $rows[] = [
                'advisor' => [
                    'id' => (string) $adv->id,
                    'name' => $adv->name,
                    'code' => $adv->code,
                    'email' => $adv->email,
                    'portfolioId' => '',
                    'portfolioName' => $portfolioName,
                ],
                'assignedCustomers' => $assignedCustomers,
                'managedCustomers' => $managedCustomers,
                'unmanagedCustomers' => $unmanagedCustomers,
                'totalInteractions' => $totalInteractions,
                'intensity' => $intensity,
                'coveragePercent' => $coveragePercent,
                'productivityScore' => $productivityScore,
                'cd' => $cd,
                'ci' => $ci,
                'il' => $il,
                'nc' => $nc,
                'contactability' => $contactability,
                'contactabilityPercent' => $contactability,
                'pdpCount' => $pdpCount,
                'pdpAmount' => $pdpAmount,
                'paymentsCount' => $paymentsCount,
                'paymentAmount' => $paymentAmount,
                'collectedAmount' => $paymentAmount,
            ];
        }

        usort($rows, fn ($a, $b) => $b['totalInteractions'] <=> $a['totalInteractions']);

        // 6. Gestiones sin atribución de asesor (advisor_id IS NULL) — categoría separada
        $unattributed = null;
        if (! $isAdvisor) {
            $unattrQuery = DB::table('interactions as i')
                ->leftJoin('contact_results as cr', 'cr.id', '=', 'i.contact_result_id')
                ->leftJoin('contact_groups as cg', 'cg.id', '=', 'cr.contact_group_id')
                ->whereNull('i.advisor_id')
                ->where('i.is_valid', true);
            if (! $includeDemo) {
                $unattrQuery->where('i.is_demo', false);
            }
            if ($from = $request->query('from')) {
                $unattrQuery->where('i.managed_at', '>=', $from . ' 00:00:00');
            }
            if ($to = $request->query('to')) {
                $unattrQuery->where('i.managed_at', '<=', $to . ' 23:59:59');
            }

            $uAgg = $unattrQuery
                ->selectRaw("
                    COUNT(*) AS total_interactions,
                    COUNT(DISTINCT i.client_id) AS managed_clients,
                    SUM(CASE WHEN cr.official_contact_type = 'CONTACTO EFECTIVO' OR (cr.official_contact_type IS NULL AND cg.code = 'CD') THEN 1 ELSE 0 END) AS effective_cnt
                ")
                ->first();

            $uTotal = (int) ($uAgg->total_interactions ?? 0);
            $uEff = (int) ($uAgg->effective_cnt ?? 0);
            $unattributed = [
                'totalInteractions' => $uTotal,
                'managedClients' => (int) ($uAgg->managed_clients ?? 0),
                'effectiveContacts' => $uEff,
                'contactabilityPercent' => $uTotal > 0 ? round(($uEff / $uTotal) * 100, 1) : 0.0,
            ];
        }

        return response()->json([
            'data' => $rows,
            'unattributed' => $unattributed,
        ]);
    }
}
