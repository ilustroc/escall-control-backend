<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\PaymentPromise;
use App\Models\PaymentReconciliation;
use App\Services\PaymentPromiseService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class PaymentController extends Controller
{
    public function __construct(
        protected PaymentPromiseService $promiseService
    ) {}

    /**
     * Lista pagos con filtros, estadísticas agregadas y aislamiento estricto de roles.
     */
    public function index(Request $request): JsonResponse
    {
        // Ejecutar conciliación automática en segundo plano
        $this->promiseService->autoReconcilePayments();

        $user = $request->user();
        $isAdvisor = $user->isAdvisor();
        $advisorId = $isAdvisor ? $user->advisor_id : $request->query('advisor_id');

        $query = Payment::query()->with([
            'client.accounts',
            'portfolio',
            'advisor',
            'reconciliations.promise',
        ]);

        $includeDemo = $request->boolean('include_demo', false) || (app()->environment('testing') && ! Payment::where('is_demo', false)->exists());
        if (! $includeDemo) {
            $query->where('is_demo', false);
        }

        // Aislamiento por Asesor
        if ($advisorId && $advisorId !== 'todos') {
            $query->where('advisor_id', $advisorId);
        }

        // Filtro por cartera
        if ($portfolioId = $request->query('portfolio_id')) {
            if ($portfolioId !== 'todos') {
                $query->where('portfolio_id', $portfolioId);
            }
        }

        // Filtro por canal bancario
        if ($channel = $request->query('channel')) {
            if ($channel !== 'todos') {
                $query->where('channel', 'like', "%{$channel}%");
            }
        }

        // Filtro por estado de conciliación
        $status = $request->query('status') ?? $request->query('reconciliation_status');
        if ($status && $status !== 'todos') {
            if ($status === 'si' || $status === 'matched' || $status === 'conciliado') {
                $query->where('reconciled', true);
            } elseif ($status === 'no' || $status === 'unmatched' || $status === 'pendiente') {
                $query->where('reconciled', false);
            }
        }

        // Filtro por rango de fecha
        if ($from = $request->query('from')) {
            try {
                $query->whereDate('payment_date', '>=', Carbon::parse($from)->toDateString());
            } catch (\Exception) {}
        }
        if ($to = $request->query('to')) {
            try {
                $query->whereDate('payment_date', '<=', Carbon::parse($to)->toDateString());
            } catch (\Exception) {}
        }

        // Búsqueda por DNI, titular o número de operación
        if ($search = $request->query('search')) {
            $search = trim($search);
            $query->where(function ($q) use ($search) {
                $q->where('operation_number', 'like', "%{$search}%")
                  ->orWhere('account_code_raw', 'like', "%{$search}%")
                  ->orWhereHas('client', function ($cq) use ($search) {
                      $cq->where('document_number', 'like', "%{$search}%")
                         ->orWhere('full_name', 'like', "%{$search}%");
                  });
            });
        }

        // Totales agregados sobre el universo filtrado
        $filteredAll = (clone $query)->get();
        $totalAmount = (float) $filteredAll->sum('amount');
        $totalCount = $filteredAll->count();
        $uniquePayingClients = $filteredAll->pluck('client_id')->filter()->unique()->count();
        $reconciledCount = $filteredAll->where('reconciled', true)->count();
        $unmatchedCount = $filteredAll->where('reconciled', false)->count();

        // Paginación
        $perPage = min((int) $request->query('per_page', 20), 100);
        $paginated = $query->orderBy('payment_date', 'desc')->paginate($perPage);

        $items = $paginated->getCollection()->map(function (Payment $p) {
            $reconciliation = $p->reconciliations->first();
            $promise = $reconciliation?->promise;
            $account = $p->clientAccount ?? $p->client?->accounts?->first();

            return [
                'id' => (string) $p->id,
                'customerId' => (string) ($p->client_id ?? ''),
                'customerName' => $p->client?->full_name ?? 'CLIENTE PENDIENTE DE ASOCIAR',
                'customerDoc' => $p->client?->document_number ?? ($p->account_code_raw ?? 'S/D'),
                'accountId' => (string) ($account?->account_number ?? $p->account_code_raw ?? ''),
                'portfolioId' => (string) ($p->portfolio_id ?? ''),
                'portfolioName' => $p->portfolio?->name ?? 'Cartera no asignada',
                'advisorId' => (string) ($p->advisor_id ?? ''),
                'advisorName' => $p->advisor?->name ?? ($p->advisor_name_raw ?? 'No asignado'),
                'amount' => (float) $p->amount,
                'paymentDate' => $p->payment_date?->format('Y-m-d') ?? '',
                'channel' => $p->channel ?? 'Ventanilla',
                'operationNumber' => $p->operation_number ?? 'S/N',
                'promiseId' => (string) ($promise?->id ?? ''),
                'promiseAmount' => $promise ? (float) $promise->amount : null,
                'reconciled' => (bool) $p->reconciled,
                'reconciliationStatus' => $p->reconciliation_status,
                'reconciledAt' => $reconciliation?->reconciled_at?->toIso8601String(),
                'period' => '202611',
            ];
        });

        return response()->json([
            'data' => $items,
            'summary' => [
                'totalAmount' => $totalAmount,
                'totalCount' => $totalCount,
                'uniquePayingClients' => $uniquePayingClients,
                'reconciledCount' => $reconciledCount,
                'unmatchedCount' => $unmatchedCount,
            ],
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
                'last_page' => $paginated->lastPage(),
            ],
        ]);
    }

    /**
     * Muestra el detalle de un pago específico.
     */
    public function show(int $id, Request $request): JsonResponse
    {
        $user = $request->user();
        $isAdvisor = $user->isAdvisor();

        $payment = Payment::with([
            'client.accounts.portfolio',
            'portfolio',
            'advisor',
            'reconciliations.promise',
        ])->find($id);

        if (! $payment) {
            return response()->json(['message' => 'Pago no encontrado'], Response::HTTP_NOT_FOUND);
        }

        // Aislamiento por Asesor
        if ($isAdvisor && $payment->advisor_id !== $user->advisor_id) {
            return response()->json(['message' => 'Acceso denegado a este comprobante'], Response::HTTP_FORBIDDEN);
        }

        $reconciliation = $payment->reconciliations->first();
        $promise = $reconciliation?->promise;

        return response()->json([
            'data' => [
                'id' => (string) $payment->id,
                'customerId' => (string) ($payment->client_id ?? ''),
                'customerName' => $payment->client?->full_name,
                'customerDoc' => $payment->client?->document_number,
                'accountCode' => $payment->account_code_raw,
                'portfolio' => $payment->portfolio ? [
                    'id' => (string) $payment->portfolio->id,
                    'name' => $payment->portfolio->name,
                    'code' => $payment->portfolio->code,
                ] : null,
                'advisor' => $payment->advisor ? [
                    'id' => (string) $payment->advisor->id,
                    'name' => $payment->advisor->name,
                ] : null,
                'amount' => (float) $payment->amount,
                'paymentDate' => $payment->payment_date?->format('Y-m-d'),
                'channel' => $payment->channel,
                'operationNumber' => $payment->operation_number,
                'rawOperationType' => $payment->raw_operation_type,
                'reconciled' => (bool) $payment->reconciled,
                'reconciliationStatus' => $payment->reconciliation_status,
                'reconciliation' => $reconciliation ? [
                    'id' => $reconciliation->id,
                    'promiseId' => (string) $reconciliation->payment_promise_id,
                    'reconciledAmount' => (float) $reconciliation->reconciled_amount,
                    'reconciledAt' => $reconciliation->reconciled_at?->toIso8601String(),
                    'notes' => $reconciliation->notes,
                    'promiseAmount' => $promise ? (float) $promise->amount : null,
                    'promiseDate' => $promise?->promise_date?->format('Y-m-d'),
                ] : null,
            ],
        ]);
    }

    /**
     * Concilia manualmente o asocia un pago contra una promesa de pago existente.
     */
    public function reconcile(Request $request): JsonResponse
    {
        if ((config('escall.data_source') === 'production_readonly' || app()->environment('production')) && ! config('escall.allow_operational_writes', false)) {
            return response()->json([
                'message' => 'La conciliación sobre datos operativos está deshabilitada en modo productivo hasta autorización expresa.',
            ], Response::HTTP_FORBIDDEN);
        }
        $validated = $request->validate([
            'payment_id' => 'required|exists:payments,id',
            'payment_promise_id' => 'required|exists:payment_promises,id',
            'notes' => 'nullable|string|max:500',
        ]);

        $user = $request->user();
        if ($user->isAdvisor()) {
            return response()->json([
                'message' => 'Los asesores no tienen permisos para autorizar conciliaciones bancarias.',
            ], Response::HTTP_FORBIDDEN);
        }

        $payment = Payment::findOrFail($validated['payment_id']);
        $promise = PaymentPromise::findOrFail($validated['payment_promise_id']);

        if ($payment->reconciled) {
            return response()->json([
                'message' => 'Este pago ya se encuentra conciliado.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        DB::transaction(function () use ($payment, $promise, $user, $validated) {
            PaymentReconciliation::create([
                'payment_id' => $payment->id,
                'payment_promise_id' => $promise->id,
                'reconciled_by_user_id' => $user->id,
                'reconciled_amount' => $payment->amount,
                'reconciled_at' => Carbon::now('America/Lima'),
                'notes' => $validated['notes'] ?? 'Conciliación manual confirmada por ' . $user->name,
            ]);

            $payment->update([
                'reconciliation_status' => Payment::STATUS_MATCHED,
                'reconciled' => true,
                'client_id' => $promise->client_id,
                'portfolio_id' => $promise->portfolio_id,
                'advisor_id' => $promise->advisor_id,
            ]);

            $status = ($payment->amount >= $promise->amount)
                ? PaymentPromise::STATUS_CUMPLIDA
                : PaymentPromise::STATUS_PARCIAL;

            $promise->update([
                'status' => $status,
                'fulfilled_at' => Carbon::now('America/Lima'),
                'fulfilled_amount' => $payment->amount,
            ]);

            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'PAYMENT_MANUAL_RECONCILIATION',
                'entity_type' => Payment::class,
                'entity_id' => $payment->id,
                'new_values' => [
                    'payment_promise_id' => $promise->id,
                    'amount' => $payment->amount,
                    'reconciled_by' => $user->email,
                ],
            ]);
        });

        return response()->json([
            'message' => 'Pago conciliado exitosamente con la promesa de pago.',
            'data' => [
                'paymentId' => (string) $payment->id,
                'promiseId' => (string) $promise->id,
                'status' => 'conciliado',
            ],
        ]);
    }
}
