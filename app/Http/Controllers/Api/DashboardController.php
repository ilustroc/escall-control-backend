<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AssignmentPeriod;
use App\Models\Client;
use App\Models\ClientAccount;
use App\Models\Interaction;
use App\Models\Payment;
use App\Models\PaymentPromise;
use App\Models\Portfolio;
use App\Services\AdvisorScopeGuard;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    /**
     * Calcula los KPIs operacionales del Dashboard según las reglas documentadas.
     * Soporta filtros de periodo, cartera y asesor con aislamiento estricto de roles.
     */
    public function kpis(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($denied = AdvisorScopeGuard::denyIfUnauthorized($user)) {
            return $denied;
        }
        $isAdvisor = $user->isAdvisor();
        $advisorId = $isAdvisor ? $user->advisor_id : $request->query('advisor_id');
        $portfolioId = $request->query('portfolio_id');
        if ($portfolioId === 'todos') {
            $portfolioId = null;
        }

        $periodCode = $request->query('period', '202611');
        if ($periodCode === 'todos') {
            $periodCode = null;
        }

        $period = $periodCode ? AssignmentPeriod::where('code', $periodCode)->first() : null;
        $periodId = $period?->id;

        $from = $request->query('from');
        $to = $request->query('to');
        $includeDemo = ! app()->environment('production')
            && ($request->has('include_demo')
                ? $request->boolean('include_demo')
                : (app()->environment('testing') || ! Client::where('is_demo', false)->exists()));

        // 1. Clientes Asignados y Cuentas
        $assignedClientsQuery = Client::query();
        if (! $includeDemo) {
            $assignedClientsQuery->where('is_demo', false);
        }

        if ($advisorId) {
            $assignedClientsQuery->whereHas('accounts.assignments', function ($q) use ($advisorId, $periodId, $includeDemo) {
                $q->where('advisor_id', $advisorId);
                if (! $includeDemo) {
                    $q->where('is_demo', false);
                }
                if ($periodId) {
                    $q->where('assignment_period_id', $periodId);
                }
            });
        } elseif ($periodId) {
            $assignedClientsQuery->whereHas('accounts.assignments', function ($q) use ($periodId, $includeDemo) {
                if (! $includeDemo) {
                    $q->where('is_demo', false);
                }
                $q->where('assignment_period_id', $periodId);
            });
        }

        if ($portfolioId) {
            $assignedClientsQuery->whereHas('accounts', function ($q) use ($portfolioId, $includeDemo) {
                if (! $includeDemo) {
                    $q->where('is_demo', false);
                }
                $q->where('portfolio_id', $portfolioId);
            });
        }

        $assignedClientIds = $assignedClientsQuery->pluck('id')->toArray();
        $totalAssignedCustomers = count($assignedClientIds);

        // Cuentas y Deuda Asignada
        $accountsQuery = ClientAccount::query();
        if (! $includeDemo) {
            $accountsQuery->where('is_demo', false);
        }

        if ($advisorId) {
            $accountsQuery->whereHas('assignments', function ($q) use ($advisorId, $periodId, $includeDemo) {
                $q->where('advisor_id', $advisorId);
                if (! $includeDemo) {
                    $q->where('is_demo', false);
                }
                if ($periodId) {
                    $q->where('assignment_period_id', $periodId);
                }
            });
        } elseif ($periodId) {
            $accountsQuery->whereHas('assignments', function ($q) use ($periodId, $includeDemo) {
                if (! $includeDemo) {
                    $q->where('is_demo', false);
                }
                $q->where('assignment_period_id', $periodId);
            });
        }

        if ($portfolioId) {
            $accountsQuery->where('portfolio_id', $portfolioId);
        }

        $totalAssignedAccounts = (clone $accountsQuery)->count();
        $totalDebtAssigned = (float) ((clone $accountsQuery)->sum('total_debt') ?? 0);

        // 2. Gestiones Realizadas (Interactions)
        $interactionsQuery = Interaction::query()->where('is_valid', true);
        if (! $includeDemo) {
            $interactionsQuery->where('is_demo', false);
        }

        if ($advisorId) {
            $interactionsQuery->where('advisor_id', $advisorId);
        }
        if ($portfolioId) {
            $interactionsQuery->where('portfolio_id', $portfolioId);
        }
        if ($from) {
            try {
                $interactionsQuery->where('managed_at', '>=', Carbon::parse($from)->startOfDay());
            } catch (\Exception) {}
        } elseif ($period) {
            $interactionsQuery->where('managed_at', '>=', Carbon::parse($period->start_date)->startOfDay());
        }

        if ($to) {
            try {
                $interactionsQuery->where('managed_at', '<=', Carbon::parse($to)->endOfDay());
            } catch (\Exception) {}
        } elseif ($period) {
            $interactionsQuery->where('managed_at', '<=', Carbon::parse($period->end_date)->endOfDay());
        }

        $allInteractions = (clone $interactionsQuery)->with(['contactResult.group'])->get();
        $totalInteractions = $allInteractions->count();

        // 3. Clientes Gestionados (únicos que tienen gestiones dentro del universo asignado)
        $managedClientIdsFromInteractions = (clone $interactionsQuery)
            ->whereNotNull('client_id')
            ->distinct()
            ->pluck('client_id')
            ->toArray();

        if (!empty($assignedClientIds)) {
            $managedClientIds = array_values(array_intersect($assignedClientIds, $managedClientIdsFromInteractions));
            $managedCustomers = count($managedClientIds);
        } else {
            $managedCustomers = count($managedClientIdsFromInteractions);
        }

        $unmanagedCustomers = max(0, $totalAssignedCustomers - $managedCustomers);

        // 4. Cobertura e Intensidad
        $coveragePercent = $totalAssignedCustomers > 0
            ? round(($managedCustomers / $totalAssignedCustomers) * 100, 1)
            : 0.0;

        $intensity = $managedCustomers > 0
            ? round($totalInteractions / $managedCustomers, 2)
            : 0.0;

        // 5. Contactabilidad y Distribución de Tipificaciones (CD, CI, IL, NC)
        $cdCount = 0;
        $ciCount = 0;
        $ilCount = 0;
        $ncCount = 0;

        foreach ($allInteractions as $interaction) {
            $groupId = $interaction->contactResult?->contact_group_id;
            $code = $interaction->contactResult?->group?->code;

            if ($groupId === 1 || $code === 'CD') {
                $cdCount++;
            } elseif ($groupId === 2 || $code === 'CI') {
                $ciCount++;
            } elseif ($groupId === 3 || $code === 'IL') {
                $ilCount++;
            } elseif ($groupId === 4 || $code === 'NC') {
                $ncCount++;
            }
        }

        $totalClassified = $cdCount + $ciCount + $ilCount + $ncCount;
        $contactDenominator = $cdCount + $ciCount + $ncCount;
        $contactabilityPercent = $contactDenominator > 0
            ? round((($cdCount + $ciCount) / $contactDenominator) * 100, 1)
            : ($totalClassified > 0 ? round((($cdCount + $ciCount) / $totalClassified) * 100, 1) : 0.0);

        $cdPercent = $totalClassified > 0 ? round(($cdCount / $totalClassified) * 100, 1) : 0.0;
        $ciPercent = $totalClassified > 0 ? round(($ciCount / $totalClassified) * 100, 1) : 0.0;
        $ilPercent = $totalClassified > 0 ? round(($ilCount / $totalClassified) * 100, 1) : 0.0;
        $ncPercent = $totalClassified > 0 ? round(($ncCount / $totalClassified) * 100, 1) : 0.0;

        // 6. Promesas de Pago (PDP)
        $promisesQuery = PaymentPromise::query();
        if (! $includeDemo) {
            $promisesQuery->where('is_demo', false);
        }
        if ($advisorId) {
            $promisesQuery->where('advisor_id', $advisorId);
        }
        if ($portfolioId) {
            $promisesQuery->where('portfolio_id', $portfolioId);
        }
        if ($from) {
            $promisesQuery->where('promise_date', '>=', $from);
        } elseif ($period) {
            $promisesQuery->where('promise_date', '>=', $period->start_date);
        }
        if ($to) {
            $promisesQuery->where('promise_date', '<=', $to);
        } elseif ($period) {
            $promisesQuery->where('promise_date', '<=', $period->end_date);
        }

        $allPromises = (clone $promisesQuery)->get();
        $pdpCount = $allPromises->count();
        $pdpTotalAmount = (float) $allPromises->sum('amount');
        $pdpCompliedCount = $allPromises->where('status', PaymentPromise::STATUS_CUMPLIDA)->count();
        $pdpCompliedAmount = (float) $allPromises->where('status', PaymentPromise::STATUS_CUMPLIDA)->sum('fulfilled_amount');

        $pdpEvaluable = $allPromises->filter(function ($p) {
            return in_array($p->status, [PaymentPromise::STATUS_CUMPLIDA, PaymentPromise::STATUS_VENCIDA, 'incumplida']);
        })->count();

        $pdpComplianceRate = $pdpEvaluable > 0
            ? round(($pdpCompliedCount / $pdpEvaluable) * 100, 1)
            : ($pdpCount > 0 ? round(($pdpCompliedCount / $pdpCount) * 100, 1) : 0.0);

        // 7. Pagos y Conciliaciones
        $paymentsQuery = Payment::query();
        if (! $includeDemo) {
            $paymentsQuery->where('is_demo', false);
        }
        if ($advisorId) {
            $paymentsQuery->where('advisor_id', $advisorId);
        }
        if ($portfolioId) {
            $paymentsQuery->where('portfolio_id', $portfolioId);
        }
        if ($from) {
            $paymentsQuery->where('payment_date', '>=', $from);
        } elseif ($period) {
            $paymentsQuery->where('payment_date', '>=', $period->start_date);
        }
        if ($to) {
            $paymentsQuery->where('payment_date', '<=', $to);
        } elseif ($period) {
            $paymentsQuery->where('payment_date', '<=', $period->end_date);
        }

        $allPayments = (clone $paymentsQuery)->get();
        $totalPaidAmount = (float) $allPayments->sum('amount');
        $customersWithPayment = $allPayments->pluck('client_id')->filter()->unique()->count();

        $reconciledPayments = $allPayments->where('reconciled', true);
        $reconciledCount = $reconciledPayments->count();
        $reconciledAmount = (float) $reconciledPayments->sum('amount');

        // 8. Evolución Horaria (08:00 a 18:00)
        $hours = ['08:00', '09:00', '10:00', '11:00', '12:00', '13:00', '14:00', '15:00', '16:00', '17:00', '18:00'];
        $hourlyMap = [];
        foreach ($hours as $h) {
            $hourlyMap[$h] = ['hora' => $h, 'gestiones' => 0, 'contactoDirecto' => 0];
        }

        foreach ($allInteractions as $interaction) {
            if (!$interaction->managed_at) continue;
            $hourKey = $interaction->managed_at->format('H') . ':00';
            if (isset($hourlyMap[$hourKey])) {
                $hourlyMap[$hourKey]['gestiones']++;
                $groupId = $interaction->contactResult?->contact_group_id;
                if ($groupId === 1) {
                    $hourlyMap[$hourKey]['contactoDirecto']++;
                }
            }
        }
        $hourlyEvolution = array_values($hourlyMap);

        // 9. Evolución Diaria de Productividad
        $dailyMap = [];
        foreach ($allInteractions as $interaction) {
            if (!$interaction->managed_at) continue;
            $day = $interaction->managed_at->format('Y-m-d');
            if (!isset($dailyMap[$day])) {
                $dailyMap[$day] = [
                    'dia' => Carbon::parse($day)->format('d M'),
                    'date' => $day,
                    'gestiones' => 0,
                    'contactoDirecto' => 0,
                    'promesas' => 0,
                ];
            }
            $dailyMap[$day]['gestiones']++;
            if ($interaction->contactResult?->contact_group_id === 1) {
                $dailyMap[$day]['contactoDirecto']++;
            }
        }

        foreach ($allPromises as $promise) {
            $day = $promise->created_at ? $promise->created_at->format('Y-m-d') : $promise->promise_date?->format('Y-m-d');
            if ($day) {
                if (!isset($dailyMap[$day])) {
                    $dailyMap[$day] = [
                        'dia' => Carbon::parse($day)->format('d M'),
                        'date' => $day,
                        'gestiones' => 0,
                        'contactoDirecto' => 0,
                        'promesas' => 0,
                    ];
                }
                $dailyMap[$day]['promesas']++;
            }
        }

        ksort($dailyMap);
        $dailyEvolution = array_values($dailyMap);

        // 10. Comparativo por Cartera (exclusivo para supervisor/administrador/analista)
        $portfolioComparison = [];
        if (!$isAdvisor) {
            $portfoliosQuery = Portfolio::where('active', true);
            if (! $includeDemo) {
                $portfoliosQuery->whereNotIn('code', ['CARTERA_A', 'CARTERA_B', 'CARTERA_C']);
            }
            $portfolios = $portfoliosQuery->get();

            foreach ($portfolios as $p) {
                // Clientes asignados en esta cartera
                $pCustsQuery = Client::whereHas('accounts', fn($q) => $q->where('portfolio_id', $p->id));
                if (! $includeDemo) {
                    $pCustsQuery->where('is_demo', false);
                }
                if ($periodId) {
                    $pCustsQuery->whereHas('accounts.assignments', function ($q) use ($periodId, $includeDemo) {
                        if (! $includeDemo) {
                            $q->where('is_demo', false);
                        }
                        $q->where('assignment_period_id', $periodId);
                    });
                }
                $pCustCount = $pCustsQuery->count();

                // Cuentas en esta cartera
                $pAccountsQuery = ClientAccount::where('portfolio_id', $p->id);
                if (! $includeDemo) {
                    $pAccountsQuery->where('is_demo', false);
                }
                if ($periodId) {
                    $pAccountsQuery->whereHas('assignments', function ($q) use ($periodId, $includeDemo) {
                        if (! $includeDemo) {
                            $q->where('is_demo', false);
                        }
                        $q->where('assignment_period_id', $periodId);
                    });
                }
                $pAccountsCount = $pAccountsQuery->count();

                // Gestiones en esta cartera
                $pInts = Interaction::where('portfolio_id', $p->id)->where('is_valid', true);
                if (! $includeDemo) {
                    $pInts->where('is_demo', false);
                }
                if ($period) {
                    $pInts->whereBetween('managed_at', [
                        Carbon::parse($period->start_date)->startOfDay(),
                        Carbon::parse($period->end_date)->endOfDay(),
                    ]);
                }
                $pTotalInts = (clone $pInts)->count();
                $pLinkedCount = (clone $pInts)->whereNotNull('client_id')->count();
                $pUnlinkedCount = (clone $pInts)->whereNull('client_id')->count();
                $pManagedClientsCount = (clone $pInts)->whereNotNull('client_id')->distinct('client_id')->count('client_id');

                $pPromQuery = PaymentPromise::where('portfolio_id', $p->id);
                if (! $includeDemo) {
                    $pPromQuery->where('is_demo', false);
                }
                if ($period) {
                    $pPromQuery->whereBetween('promise_date', [$period->start_date, $period->end_date]);
                }
                $pPromCount = $pPromQuery->count();

                $pCov = $pCustCount > 0 ? round(($pManagedClientsCount / $pCustCount) * 100, 1) : 0.0;
                $estado = $pCustCount > 0
                    ? ($pUnlinkedCount === 0 ? 'VALIDADO' : 'PRELIMINAR')
                    : 'SIN_ASIGNACION';

                $portfolioComparison[] = [
                    'id' => $p->id,
                    'name' => str_replace('CART-', '', $p->code),
                    'fullName' => $p->name,
                    'asignados' => $pCustCount,
                    'clientes' => $pCustCount,
                    'cuentas' => $pAccountsCount,
                    'asignaciones' => $pAccountsCount,
                    'gestiones' => $pTotalInts,
                    'totalGestiones' => $pTotalInts,
                    'gestionados' => $pManagedClientsCount,
                    'vinculadas' => $pLinkedCount,
                    'pendientes' => $pUnlinkedCount,
                    'promesas' => $pPromCount,
                    'cobertura' => $pCov,
                    'estado' => $estado,
                ];
            }
        }

        // Indicadores de Integridad de Asignación y Vinculación
        $unlinkedCount = (clone $interactionsQuery)->whereNull('client_id')->count();
        $linkedCount = (clone $interactionsQuery)->whereNotNull('client_id')->count();
        $isAssignmentDefinitive = ($totalAssignedCustomers > 0 && $unlinkedCount === 0);

        return response()->json([
            'data' => [
                'totalAssignedCustomers' => $totalAssignedCustomers,
                'totalAssignedAccounts' => $totalAssignedAccounts,
                'totalDebtAssigned' => $totalDebtAssigned,
                'managedCustomers' => $managedCustomers,
                'unmanagedCustomers' => $unmanagedCustomers,
                'totalInteractions' => $totalInteractions,
                'coveragePercent' => $coveragePercent,
                'intensity' => $intensity,
                'contactabilityPercent' => $contactabilityPercent,
                'cdCount' => $cdCount,
                'ciCount' => $ciCount,
                'ilCount' => $ilCount,
                'ncCount' => $ncCount,
                'cdPercent' => $cdPercent,
                'ciPercent' => $ciPercent,
                'ilPercent' => $ilPercent,
                'ncPercent' => $ncPercent,
                'pdpCount' => $pdpCount,
                'pdpTotalAmount' => $pdpTotalAmount,
                'pdpCompliedCount' => $pdpCompliedCount,
                'pdpCompliedAmount' => $pdpCompliedAmount,
                'pdpComplianceRate' => $pdpComplianceRate,
                'customersWithPayment' => $customersWithPayment,
                'totalPaidAmount' => $totalPaidAmount,
                'reconciledPaymentsCount' => $reconciledCount,
                'reconciledPaymentsAmount' => $reconciledAmount,
                'hourlyEvolution' => $hourlyEvolution,
                'dailyEvolution' => $dailyEvolution,
                'portfolioComparison' => $portfolioComparison,
                'metadata' => [
                    'isAssignmentDefinitive' => $isAssignmentDefinitive,
                    'unlinkedInteractionsCount' => $unlinkedCount,
                    'linkedInteractionsCount' => $linkedCount,
                    'preliminaryNotice' => $unlinkedCount > 0
                        ? "Existen {$unlinkedCount} gestiones sin vincular a asignaciones. Cobertura calculada de forma preliminar sobre titulares identificados."
                        : null,
                ],
            ],
        ]);
    }
}
