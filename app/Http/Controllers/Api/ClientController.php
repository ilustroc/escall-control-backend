<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Assignment;
use App\Models\AssignmentPeriod;
use App\Models\Client;
use App\Services\AdvisorScopeGuard;
use App\Services\Production\ProductionReadRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ClientController extends Controller
{
    public function __construct(
        protected ProductionReadRepository $prodRead
    ) {}

    /**
     * Lista clientes con filtros, paginación y aislamiento estricto por asesor.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($denied = AdvisorScopeGuard::denyIfUnauthorized($user)) {
            return $denied;
        }
        if ($this->prodRead->isProductionReadOnlyMode()) {
            return response()->json($this->prodRead->listClients($request->query(), $user));
        }
        $isAdvisor = $user->isAdvisor();
        // Los asesores no tienen cartera fija; solo filtrar por advisor_id si se especifica explícitamente en la consulta
        $advisorId = $isAdvisor ? null : $request->query('advisor_id');

        $periodCode = $request->query('period', '202611');
        $period = AssignmentPeriod::where('code', $periodCode)->first();
        $periodId = $period?->id;

        $query = Client::query();
        $includeDemo = ! app()->environment('production')
            && ($request->boolean('include_demo', false) || (app()->environment('testing') && ! Client::where('is_demo', false)->exists()));
        if (! $includeDemo) {
            $query->where('is_demo', false);
        }

        // 1. Aislamiento por Asesor / Filtro de Asesor
        if ($isAdvisor) {
            // Si el asesor tiene asignaciones explícitas, acotar a ellas; si la cartera no tiene asesores asignados, no bloquear
            $hasAssigned = Assignment::where('advisor_id', $user->advisor_id)->exists();
            if ($hasAssigned) {
                $query->whereHas('accounts.assignments', function ($q) use ($user, $periodId) {
                    $q->where('advisor_id', $user->advisor_id);
                    if ($periodId) {
                        $q->where('assignment_period_id', $periodId);
                    }
                });
            }
        } elseif ($advisorId = $request->query('advisor_id')) {
            $query->whereHas('accounts.assignments', function ($q) use ($advisorId, $periodId) {
                $q->where('advisor_id', $advisorId);
                if ($periodId) {
                    $q->where('assignment_period_id', $periodId);
                }
            });
        }

        // 2. Filtro por Cartera
        if ($portfolioId = $request->query('portfolio_id')) {
            $query->whereHas('accounts', function ($q) use ($portfolioId) {
                $q->where('portfolio_id', $portfolioId);
            });
        }

        // 3. Búsqueda por DNI o Nombre
        if ($search = $request->query('search')) {
            $search = trim($search);
            $query->where(function ($q) use ($search) {
                $q->where('document_number', 'like', "%{$search}%")
                  ->orWhere('full_name', 'like', "%{$search}%");
            });
        }

        // 4. Filtro por Estado de Gestión (gestionado / sin_gestion)
        $status = $request->query('status');
        if ($status === 'sin_gestion' || $status === 'sin-gestion') {
            $query->whereDoesntHave('interactions');
        } elseif ($status === 'gestionado') {
            $query->whereHas('interactions');
        }

        // Paginación
        $perPage = min((int) $request->query('per_page', 15), 100);
        $paginated = $query->with([
            'accounts.portfolio',
            'accounts.assignments' => function ($q) use ($periodId) {
                if ($periodId) {
                    $q->where('assignment_period_id', $periodId);
                }
                $q->with('advisor');
            },
        ])->paginate($perPage);

        // Transformación para respuesta JSON
        $data = $paginated->getCollection()->map(function (Client $client) {
            $firstAccount = $client->accounts->first();
            $assignment = $firstAccount?->assignments->first();
            $assignedAdvisor = $assignment?->advisor;

            $totalDebt = (float) $client->accounts->sum('total_debt');
            $interactionsCount = $client->interactions()->count();

            return [
                'id' => (string) $client->id,
                'documentType' => $client->document_type,
                'documentNumber' => $client->document_number,
                'fullName' => $client->full_name,
                'phone' => $client->phone,
                'altPhone' => $client->alt_phone,
                'email' => $client->email,
                'department' => $client->department,
                'assignedAdvisorId' => $assignedAdvisor ? (string) $assignedAdvisor->id : null,
                'assignedAdvisorName' => $assignedAdvisor?->name ?? 'Sin Asignar',
                'portfolioId' => $firstAccount ? (string) $firstAccount->portfolio_id : null,
                'portfolioName' => $firstAccount?->portfolio?->name ?? 'Sin Cartera',
                'totalDebt' => $totalDebt,
                'managementStatus' => $interactionsCount > 0 ? 'gestionado' : 'sin_gestion',
                'interactionsCount' => $interactionsCount,
                'accountsCount' => $client->accounts->count(),
            ];
        });

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
                'last_page' => $paginated->lastPage(),
            ],
        ]);
    }

    /**
     * Retorna la Ficha 360° de un cliente con verificación de autorización por rol.
     */
    public function show(Request $request, int|string $id): JsonResponse
    {
        $user = $request->user();
        if ($denied = AdvisorScopeGuard::denyIfUnauthorized($user)) {
            return $denied;
        }

        if ($this->prodRead->isProductionReadOnlyMode()) {
            $detail = $this->prodRead->getClientDetail((string) $id, $user);
            if (! $detail) {
                return response()->json(['message' => 'Cliente no encontrado en asignación vigente.'], Response::HTTP_NOT_FOUND);
            }

            return response()->json(['data' => $detail]);
        }

        $includeDemo = ! app()->environment('production')
            && ($request->boolean('include_demo', false) || (app()->environment('testing') && ! Client::where('is_demo', false)->exists()));

        $client = Client::with([
            'accounts' => function ($q) use ($includeDemo) {
                if (! $includeDemo) {
                    $q->where('is_demo', false);
                }
                $q->with(['portfolio.entity', 'assignments.advisor']);
            },
            'interactions' => function ($q) use ($includeDemo) {
                if (! $includeDemo) {
                    $q->where('is_demo', false);
                }
                $q->with(['contactResult.group', 'advisor']);
            },
            'paymentPromises' => function ($q) use ($includeDemo) {
                if (! $includeDemo) {
                    $q->where('is_demo', false);
                }
            },
            'payments' => function ($q) use ($includeDemo) {
                if (! $includeDemo) {
                    $q->where('is_demo', false);
                }
            },
        ])->find($id);

        if (! $client || (! $includeDemo && (bool) $client->is_demo)) {
            return response()->json([
                'message' => 'Cliente no encontrado.',
            ], Response::HTTP_NOT_FOUND);
        }

        // Si el asesor tiene clientes asignados formalmente, restringir a ellos.
        // Si no tiene asignaciones asignadas (ej. cartera general donde advisor_id es null), permitir acceso.
        if ($user->isAdvisor()) {
            $hasAssignedClients = Assignment::where('advisor_id', $user->advisor_id)->exists();
            if ($hasAssignedClients) {
                $isAssigned = $client->accounts->some(function ($account) use ($user) {
                    return $account->assignments->some(function ($assignment) use ($user) {
                        return (int) $assignment->advisor_id === (int) $user->advisor_id;
                    });
                });

                if (! $isAssigned) {
                    return response()->json([
                        'message' => 'Acceso denegado: este cliente no pertenece a su cartera asignada.',
                    ], Response::HTTP_FORBIDDEN);
                }
            }
        }

        $firstAccount = $client->accounts->first();
        $firstAssignment = $firstAccount?->assignments->first();

        return response()->json([
            'data' => [
                'id' => (string) $client->id,
                'documentType' => $client->document_type,
                'documentNumber' => $client->document_number,
                'fullName' => $client->full_name,
                'phone' => $client->phone,
                'altPhone' => $client->alt_phone,
                'email' => $client->email,
                'address' => $client->address,
                'city' => $client->city,
                'department' => $client->department,
                'province' => $client->province,
                'district' => $client->district,
                'entity' => $firstAccount?->entity_name_raw ?? $firstAccount?->portfolio?->entity?->name,
                'assignedAdvisorId' => $firstAssignment ? (string) $firstAssignment->advisor_id : null,
                'assignedAdvisorName' => $firstAssignment?->advisor?->name ?? 'Sin Asignar',
                'portfolioId' => $firstAccount ? (string) $firstAccount->portfolio_id : null,
                'portfolioName' => $firstAccount?->portfolio?->name ?? 'Sin Cartera',
                'totalDebt' => (float) $client->accounts->sum('total_debt'),
                'accounts' => $client->accounts->map(function ($acc) {
                    return [
                        'id' => (string) $acc->id,
                        'accountNumber' => $acc->account_number,
                        'portfolioId' => (string) $acc->portfolio_id,
                        'portfolioName' => $acc->portfolio?->name,
                        'entity' => $acc->entity_name_raw ?? $acc->portfolio?->entity?->name,
                        'product' => $acc->product,
                        'subProduct' => $acc->sub_product,
                        'vintage' => $acc->vintage,
                        'subVintage' => $acc->sub_vintage,
                        'debtType' => $acc->debt_type,
                        'judicialStatus' => $acc->judicial_status,
                        'capitalDebt' => (float) $acc->capital_amount,
                        'interestDebt' => (float) $acc->interest_amount,
                        'totalDebt' => (float) $acc->total_debt,
                        'discountAmount' => $acc->discount_amount !== null ? (float) $acc->discount_amount : null,
                        'pendingBalance' => $acc->pending_balance !== null ? (float) $acc->pending_balance : null,
                        'paymentStatus' => $acc->payment_status ?? null,
                        'accumulatedPayment' => (float) $acc->accumulated_payment,
                        'daysPastDue' => $acc->debt_age_bucket ?? '180+ días',
                        'status' => $acc->status,
                    ];
                }),
                'interactions' => $client->interactions->sortByDesc('managed_at')->values()->map(function ($int) {
                    return [
                        'id' => (string) $int->id,
                        'dateTime' => $int->managed_at?->toIso8601String(),
                        'advisorId' => $int->advisor_id ? (string) $int->advisor_id : null,
                        'advisorName' => $int->advisor?->name ?? $int->advisor_name_raw ?? 'Sin asesor en origen',
                        'portfolioCodeRaw' => $int->portfolio_code_raw,
                        'channel' => $int->channel,
                        'contactType' => $int->contactResult?->group?->code ?? 'CD',
                        'typification' => $int->contactResult?->name ?? $int->result_type_raw,
                        'notes' => $int->observation ?? '',
                        'durationSeconds' => $int->duration_seconds,
                    ];
                }),
                'promises' => $client->paymentPromises->sortByDesc('promise_date')->values()->map(function ($pdp) {
                    return [
                        'id' => (string) $pdp->id,
                        'promiseDate' => $pdp->promise_date?->toDateString(),
                        'amount' => (float) $pdp->amount,
                        'status' => $pdp->status,
                        'notes' => $pdp->notes,
                        'fulfilledAt' => $pdp->fulfilled_at?->toIso8601String(),
                        'fulfilledAmount' => $pdp->fulfilled_amount ? (float) $pdp->fulfilled_amount : null,
                    ];
                }),
                'payments' => $client->payments->sortByDesc('payment_date')->values()->map(function ($pay) {
                    return [
                        'id' => (string) $pay->id,
                        'paymentDate' => $pay->payment_date?->toDateString(),
                        'amount' => (float) $pay->amount,
                        'operationNumber' => $pay->operation_number,
                        'channel' => $pay->channel,
                        'reconciled' => (bool) $pay->reconciled,
                    ];
                }),
            ],
        ]);
    }
}
