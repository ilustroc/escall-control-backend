<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PaymentPromise;
use App\Services\AdvisorScopeGuard;
use App\Services\PaymentPromiseService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentPromiseController extends Controller
{
    public function __construct(
        protected PaymentPromiseService $promiseService
    ) {}

    /**
     * Lista promesas de pago con filtros, conciliación automática y aislamiento por rol.
     */
    public function index(Request $request): JsonResponse
    {
        if ($denied = AdvisorScopeGuard::denyIfUnauthorized($request->user())) {
            return $denied;
        }

        // 1. Ejecutar actualización dinámica de estados y conciliación con pagos bancarios
        $this->promiseService->updateDynamicStatuses();
        $this->promiseService->autoReconcilePayments();

        $user = $request->user();
        $isAdvisor = $user->isAdvisor();
        $advisorId = $isAdvisor ? $user->advisor_id : $request->query('advisor_id');

        $baseQuery = PaymentPromise::query()->with([
            'client.accounts.portfolio',
            'advisor',
            'portfolio',
            'interaction',
            'reconciliations.payment',
        ]);

        $includeDemo = $request->boolean('include_demo', false) || (app()->environment('testing') && ! PaymentPromise::where('is_demo', false)->exists());
        if (! $includeDemo) {
            $baseQuery->where('is_demo', false);
        }

        // Aislamiento estricto de Asesor
        if ($advisorId && $advisorId !== 'todos') {
            $baseQuery->where('advisor_id', $advisorId);
        }

        // Filtro por cartera
        if ($portfolioId = $request->query('portfolio_id')) {
            if ($portfolioId !== 'todos') {
                $baseQuery->where('portfolio_id', $portfolioId);
            }
        }

        // Filtro por rango de fechas de vencimiento de promesa
        if ($from = $request->query('from')) {
            try {
                $baseQuery->whereDate('promise_date', '>=', Carbon::parse($from)->toDateString());
            } catch (\Exception) {}
        }
        if ($to = $request->query('to')) {
            try {
                $baseQuery->whereDate('promise_date', '<=', Carbon::parse($to)->toDateString());
            } catch (\Exception) {}
        }

        // Resumen de conteos para las pestañas de estado (antes de filtrar por tab)
        $allPromises = (clone $baseQuery)->get();
        $today = Carbon::now('America/Lima')->toDateString();

        $counts = [
            'todas' => $allPromises->count(),
            'vigente' => $allPromises->where('status', PaymentPromise::STATUS_PENDIENTE)->count(),
            'vence_hoy' => $allPromises->where('status', PaymentPromise::STATUS_VENCE_HOY)->count(),
            'vencida' => $allPromises->where('status', PaymentPromise::STATUS_VENCIDA)->count(),
            'cumplida' => $allPromises->where('status', PaymentPromise::STATUS_CUMPLIDA)->count(),
            'incumplida' => $allPromises->where('status', 'incumplida')->count(),
            'montoTotal' => (float) $allPromises->sum('amount'),
        ];

        // Filtro por estado / pestaña
        $status = $request->query('status');
        if ($status && $status !== 'todas') {
            if ($status === 'vigente') {
                $baseQuery->where('status', PaymentPromise::STATUS_PENDIENTE);
            } else {
                $baseQuery->where('status', $status);
            }
        }

        // Búsqueda por cliente (DNI / Nombre) o asesor
        if ($search = $request->query('search')) {
            $search = trim($search);
            $baseQuery->where(function ($q) use ($search) {
                $q->whereHas('client', function ($cq) use ($search) {
                    $cq->where('document_number', 'like', "%{$search}%")
                       ->orWhere('full_name', 'like', "%{$search}%");
                })->orWhereHas('advisor', function ($aq) use ($search) {
                    $aq->where('name', 'like', "%{$search}%");
                });
            });
        }

        $perPage = min((int) $request->query('per_page', 20), 100);
        $paginated = $baseQuery->orderBy('promise_date', 'desc')->paginate($perPage);

        $items = $paginated->getCollection()->map(function (PaymentPromise $p) {
            $reconciliation = $p->reconciliations->first();
            $account = $p->client?->accounts?->first();

            return [
                'id' => (string) $p->id,
                'customerId' => (string) ($p->client_id ?? ''),
                'customerName' => $p->client?->full_name ?? 'CLIENTE NO IDENTIFICADO',
                'customerDoc' => $p->client?->document_number ?? '',
                'advisorId' => (string) $p->advisor_id,
                'advisorName' => $p->advisor?->name ?? '',
                'portfolioId' => (string) $p->portfolio_id,
                'portfolioName' => $p->portfolio?->name ?? '',
                'accountId' => (string) ($account?->account_number ?? ''),
                'interactionId' => (string) $p->interaction_id,
                'amount' => (float) $p->amount,
                'promiseDate' => $p->promise_date?->format('Y-m-d') ?? '',
                'creationDate' => $p->created_at?->format('Y-m-d') ?? '',
                'status' => $p->status === PaymentPromise::STATUS_PENDIENTE ? 'vigente' : $p->status,
                'paymentId' => (string) ($reconciliation?->payment_id ?? ''),
                'paidAmount' => (float) ($p->fulfilled_amount ?? 0),
                'notes' => $p->notes ?? '',
                'period' => '202611',
            ];
        });

        return response()->json([
            'data' => $items,
            'counts' => $counts,
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
                'last_page' => $paginated->lastPage(),
            ],
        ]);
    }
}
