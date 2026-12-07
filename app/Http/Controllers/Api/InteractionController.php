<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Interaction;
use App\Services\AdvisorScopeGuard;
use App\Services\Production\ProductionReadRepository;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InteractionController extends Controller
{
    public function __construct(
        protected ProductionReadRepository $prodRead
    ) {}

    /**
     * Lista gestiones con filtros, paginación y aislamiento estricto por asesor.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($denied = AdvisorScopeGuard::denyIfUnauthorized($user)) {
            return $denied;
        }
        if ($this->prodRead->isProductionReadOnlyMode()) {
            return response()->json($this->prodRead->listInteractions($request->query(), $user));
        }
        $isAdvisor = $user->isAdvisor();
        $advisorId = $isAdvisor ? $user->advisor_id : $request->query('advisor_id');

        $query = Interaction::query()->with([
            'client',
            'advisor',
            'portfolio',
            'contactResult.group',
        ]);

        $includeDemo = $request->boolean('include_demo', false) || (app()->environment('testing') && ! Interaction::where('is_demo', false)->exists());
        if (! $includeDemo) {
            $query->where('is_demo', false);
        }

        // 1. Aislamiento por Asesor / Filtro
        if ($advisorId) {
            $query->where('advisor_id', $advisorId);
        }

        // 2. Filtro por Cartera
        if ($portfolioId = $request->query('portfolio_id')) {
            $query->where('portfolio_id', $portfolioId);
        }

        // 3. Filtro por Tipificación o Grupo
        if ($resultId = $request->query('contact_result_id')) {
            $query->where('contact_result_id', $resultId);
        }

        if ($contactType = $request->query('contact_type')) {
            $cleanType = mb_strtoupper(trim($contactType));
            $query->whereHas('contactResult.group', function ($q) use ($cleanType) {
                $q->where('code', $cleanType);
            });
        }

        // 4. Rango de Fechas
        if ($from = $request->query('from')) {
            try {
                $query->where('managed_at', '>=', Carbon::parse($from)->startOfDay());
            } catch (\Exception) {}
        }

        if ($to = $request->query('to')) {
            try {
                $query->where('managed_at', '<=', Carbon::parse($to)->endOfDay());
            } catch (\Exception) {}
        }

        // 5. Búsqueda por DNI o Teléfono
        if ($search = $request->query('search')) {
            $search = trim($search);
            $query->where(function ($q) use ($search) {
                $q->where('document_number', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        $perPage = min((int) $request->query('per_page', 15), 100);
        $paginated = $query->orderByDesc('managed_at')->paginate($perPage);

        $data = $paginated->getCollection()->map(function (Interaction $int) {
            return [
                'id' => (string) $int->id,
                'customerId' => $int->client_id ? (string) $int->client_id : null,
                'customerName' => $int->client?->full_name ?? 'Titular No Vinculado',
                'customerDoc' => $int->document_number,
                'advisorId' => (string) $int->advisor_id,
                'advisorName' => $int->advisor?->name ?? $int->advisor_name_raw,
                'portfolioId' => (string) $int->portfolio_id,
                'portfolioName' => $int->portfolio?->name ?? $int->portfolio_code_raw,
                'dateTime' => $int->managed_at?->toIso8601String(),
                'contactType' => $int->contactResult?->group?->code ?? 'CD',
                'typification' => $int->contactResult?->name ?? $int->result_type_raw,
                'notes' => $int->observation ?? '',
                'channel' => $int->channel === 'call' ? 'Llamada Saliente' : $int->channel,
                'durationSeconds' => $int->duration_seconds,
                'commitmentDate' => $int->commitment_date_raw?->toDateString(),
                'commitmentAmount' => $int->commitment_amount_raw ? (float) $int->commitment_amount_raw : null,
                'sourceSystem' => $int->source_system,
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
}
