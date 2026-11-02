<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Advisor;
use App\Models\AssignmentPeriod;
use App\Models\Client;
use App\Models\Interaction;
use App\Models\Payment;
use App\Models\PaymentPromise;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdvisorPerformanceController extends Controller
{
    /**
     * Retorna las métricas de rendimiento por asesor.
     * Si el usuario autenticado tiene rol asesor, únicamente puede consultar su propia fila.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $isAdvisor = $user->isAdvisor();

        $advisorsQuery = Advisor::query();

        // Aislamiento estricto: asesor solo ve su propia información
        if ($isAdvisor) {
            $advisorsQuery->where('id', $user->advisor_id);
        } else {
            if ($advisorId = $request->query('advisor_id')) {
                if ($advisorId !== 'todos') {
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

        $advisors = $advisorsQuery->where('active', true)->get();

        $periodCode = $request->query('period', '202611');
        $period = ($periodCode && $periodCode !== 'todos')
            ? AssignmentPeriod::where('code', $periodCode)->first()
            : null;
        $periodId = $period?->id;

        $rows = [];

        foreach ($advisors as $adv) {
            // Clientes Asignados en el periodo
            $custQuery = Client::whereHas('accounts.assignments', function ($q) use ($adv, $periodId) {
                $q->where('advisor_id', $adv->id);
                if ($periodId) {
                    $q->where('assignment_period_id', $periodId);
                }
            });

            $assignedCustIds = (clone $custQuery)->pluck('id')->toArray();
            $assignedCustomers = count($assignedCustIds);

            // Gestiones de este asesor
            $intsQuery = Interaction::where('advisor_id', $adv->id)->where('is_valid', true);
            $allInts = (clone $intsQuery)->with(['contactResult.group'])->get();
            $totalInteractions = $allInts->count();

            // Clientes gestionados únicos
            $managedIdsFromInts = (clone $intsQuery)
                ->whereNotNull('client_id')
                ->distinct()
                ->pluck('client_id')
                ->toArray();

            $managedIds = !empty($assignedCustIds)
                ? array_values(array_intersect($assignedCustIds, $managedIdsFromInts))
                : $managedIdsFromInts;

            $managedCustomers = count($managedIds);
            $unmanagedCustomers = max(0, $assignedCustomers - $managedCustomers);

            // Intensidad
            $intensity = $managedCustomers > 0
                ? round($totalInteractions / $managedCustomers, 2)
                : 0.0;

            // Tipificaciones
            $cd = 0;
            $ci = 0;
            $il = 0;
            $nc = 0;

            foreach ($allInts as $i) {
                $groupId = $i->contactResult?->contact_group_id;
                $code = $i->contactResult?->group?->code;
                if ($groupId === 1 || $code === 'CD') $cd++;
                elseif ($groupId === 2 || $code === 'CI') $ci++;
                elseif ($groupId === 3 || $code === 'IL') $il++;
                elseif ($groupId === 4 || $code === 'NC') $nc++;
            }

            $contactDenominator = $cd + $ci + $nc;
            $totalClassified = $cd + $ci + $il + $nc;
            $contactability = $contactDenominator > 0
                ? round((($cd + $ci) / $contactDenominator) * 100, 1)
                : ($totalClassified > 0 ? round((($cd + $ci) / $totalClassified) * 100, 1) : 0.0);

            // Promesas
            $promises = PaymentPromise::where('advisor_id', $adv->id)->get();
            $pdpCount = $promises->count();
            $pdpAmount = (float) $promises->sum('amount');

            // Pagos de clientes asignados a este asesor
            $paymentAmount = (float) Payment::where('advisor_id', $adv->id)
                ->orWhere(function ($q) use ($assignedCustIds) {
                    if (!empty($assignedCustIds)) {
                        $q->whereIn('client_id', $assignedCustIds);
                    }
                })
                ->sum('amount');

            $rows[] = [
                'advisor' => [
                    'id' => (string) $adv->id,
                    'name' => $adv->name,
                    'code' => $adv->code,
                    'email' => $adv->email,
                    'portfolioId' => '',
                    'portfolioName' => $adv->portfolio_name ?? '',
                ],
                'assignedCustomers' => $assignedCustomers,
                'managedCustomers' => $managedCustomers,
                'unmanagedCustomers' => $unmanagedCustomers,
                'totalInteractions' => $totalInteractions,
                'intensity' => $intensity,
                'cd' => $cd,
                'ci' => $ci,
                'il' => $il,
                'nc' => $nc,
                'contactability' => $contactability,
                'pdpCount' => $pdpCount,
                'pdpAmount' => $pdpAmount,
                'paymentAmount' => $paymentAmount,
            ];
        }

        return response()->json([
            'data' => $rows,
        ]);
    }
}
