<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\InteractionResource;
use App\Models\Assignment;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\ClientAccount;
use App\Models\ContactResult;
use App\Models\Interaction;
use App\Models\PaymentPromise;
use App\Services\AdvisorScopeGuard;
use App\Services\Production\ProductionReadRepository;
use App\Support\OfficialTypificationCatalog;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InteractionController extends Controller
{
    public function __construct(
        protected ProductionReadRepository $prodRead
    ) {}

    /**
     * Lista gestiones con paginación server-side (15, 25, 50, 100), filtros completos
     * y aislamiento estricto por asesor.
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

        $query = $this->buildFilteredQuery($request);

        $requestedPerPage = (int) $request->query('per_page', 15);
        $perPage = in_array($requestedPerPage, [15, 25, 50, 100], true)
            ? $requestedPerPage
            : max(1, min($requestedPerPage, 100));

        $paginated = $query->orderByDesc('managed_at')->orderByDesc('id')->paginate($perPage);

        return response()->json([
            'data' => InteractionResource::collection($paginated->getCollection())->resolve($request),
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
                'last_page' => $paginated->lastPage(),
            ],
        ]);
    }

    /**
     * Exportación CSV por streaming (UTF-8 BOM) desde backend respetando filtros activos y permisos.
     */
    public function export(Request $request): StreamedResponse|JsonResponse
    {
        $user = $request->user();
        if ($denied = AdvisorScopeGuard::denyIfUnauthorized($user)) {
            return $denied;
        }

        $query = $this->buildFilteredQuery($request)->orderByDesc('managed_at')->orderByDesc('id');
        $filename = 'escall_gestiones_'.now('America/Lima')->format('Ymd_His').'.csv';

        return response()->streamDownload(function () use ($query, $request) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            // UTF-8 BOM para Excel
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'ID',
                'Fecha',
                'Hora',
                'Documento',
                'Titular',
                'Cartera',
                'Campana_Original',
                'Operacion',
                'Telefono',
                'Asesor_Usuario',
                'Canal',
                'Codigo_Tipificacion',
                'Descripcion',
                'Tipo_Contacto',
                'Peso',
                'Fecha_Compromiso',
                'Monto_Compromiso',
                'Origen',
                'Observacion',
            ]);

            foreach ($query->cursor() as $interaction) {
                $row = (new InteractionResource($interaction))->toArray($request);
                fputcsv($out, [
                    $row['id'],
                    $row['date'] ?? '',
                    $row['time'] ?? '',
                    $row['documentNumber'],
                    $row['clientName'],
                    $row['portfolioName'],
                    $row['portfolioCodeRaw'] ?? '',
                    $row['accountNumber'] ?? '',
                    $row['phone'] ?? '',
                    $row['advisorName'],
                    $row['channel'],
                    $row['typificationCode'] ?? '',
                    $row['typificationDescription'],
                    $row['contactType'],
                    $row['weight'] ?? '',
                    $row['commitmentDate'] ?? '',
                    $row['commitmentAmount'] ?? '',
                    $row['sourceSystem'],
                    $row['observation'],
                ]);
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Registra manualmente una nueva gestión operativa exclusivamente en escarperu_control
     * (controlado por ESCALL_ALLOW_MANUAL_INTERACTIONS).
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($denied = AdvisorScopeGuard::denyIfUnauthorized($user)) {
            return $denied;
        }

        if ($this->prodRead->isProductionReadOnlyMode()) {
            return response()->json([
                'message' => 'El registro manual de gestiones no está disponible en modo production_readonly.',
            ], Response::HTTP_FORBIDDEN);
        }

        if (! config('escall.allow_manual_interactions', false)) {
            return response()->json([
                'message' => 'El registro manual de gestiones está deshabilitado (ESCALL_ALLOW_MANUAL_INTERACTIONS=false).',
            ], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'client_id' => 'required|integer|exists:clients,id',
            'portfolio_id' => 'required|integer|exists:portfolios,id',
            'client_account_id' => 'nullable|integer|exists:client_accounts,id',
            'phone' => 'nullable|string|max:64',
            'channel' => 'required|string|in:call,whatsapp,sms,email,presencial,otro',
            'managed_at' => 'nullable|date',
            'typification_code' => 'required_without:contact_result_id|nullable|string|max:50',
            'contact_result_id' => 'required_without:typification_code|nullable|integer|exists:contact_results,id',
            'observation' => 'required|string|min:3|max:2000',
            'next_call_at' => 'nullable|date',
            'has_commitment' => 'nullable|boolean',
            'commitment_date' => 'nullable|date',
            'commitment_amount' => 'nullable|numeric|gt:0',
            'idempotency_key' => 'nullable|string|max:120',
        ]);

        $client = Client::findOrFail($validated['client_id']);
        if (app()->environment('production') && (bool) $client->is_demo) {
            return response()->json([
                'message' => 'No se permite registrar gestiones reales sobre un cliente de demostración.',
            ], Response::HTTP_FORBIDDEN);
        }

        // Validar relación cliente-cuenta-cartera
        $account = null;
        if (! empty($validated['client_account_id'])) {
            $account = ClientAccount::where('id', $validated['client_account_id'])
                ->where('client_id', $client->id)
                ->where('portfolio_id', $validated['portfolio_id'])
                ->first();

            if (! $account) {
                return response()->json([
                    'message' => 'La operación seleccionada no pertenece al cliente y cartera indicados.',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        // Aislamiento estricto: el asesor solo puede registrar gestiones para clientes realmente asignados
        if ($user->isAdvisor()) {
            $isAssigned = $user->advisor_id && Assignment::where('advisor_id', $user->advisor_id)
                ->whereHas('clientAccount', fn ($q) => $q->where('client_id', $client->id))
                ->exists();

            if (! $isAssigned) {
                return response()->json([
                    'message' => 'Acceso denegado: solo puede registrar gestiones para clientes asignados a su cartera.',
                ], Response::HTTP_FORBIDDEN);
            }
        }

        // Resolver tipificación, tipo de contacto y peso estrictamente desde el catálogo backend
        $contactResult = null;
        $officialCode = null;
        if (! empty($validated['typification_code'])) {
            $officialCode = OfficialTypificationCatalog::resolveCode($validated['typification_code']);
            if ($officialCode === null) {
                return response()->json([
                    'message' => 'Código de tipificación oficial no reconocido.',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $codeToId = OfficialTypificationCatalog::syncToDatabase();
            $contactResult = ContactResult::with('group')->findOrFail($codeToId[$officialCode]);
        } else {
            $contactResult = ContactResult::with('group')->findOrFail($validated['contact_result_id']);
            $officialCode = OfficialTypificationCatalog::resolveCode($contactResult->code) ?? $contactResult->code;
        }

        $hasCommitment = (bool) ($validated['has_commitment'] ?? false);
        if ($hasCommitment && (empty($validated['commitment_date']) || empty($validated['commitment_amount']))) {
            return response()->json([
                'message' => 'Para registrar un compromiso de pago debe indicar fecha y monto comprometidos válidos.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $managedAt = ! empty($validated['managed_at'])
            ? Carbon::parse($validated['managed_at'], 'America/Lima')
            : Carbon::now('America/Lima');

        $fingerprintSeed = ! empty($validated['idempotency_key'])
            ? 'manual:'.$user->id.':'.$validated['idempotency_key']
            : 'manual:'.$user->id.':'.$client->id.':'.$managedAt->toIso8601String().':'.$officialCode.':'.md5($validated['observation']);
        $fingerprint = hash('sha256', $fingerprintSeed);

        // Idempotencia: si ya existe una gestión con la misma huella, devolverla sin duplicar
        $existing = Interaction::with(['client.accounts', 'clientAccount', 'advisor', 'createdBy', 'portfolio', 'contactResult.group'])
            ->where('source_fingerprint', $fingerprint)
            ->first();

        if ($existing) {
            return response()->json([
                'message' => 'Gestión ya registrada previamente (idempotencia confirmada).',
                'data' => (new InteractionResource($existing))->toArray($request),
            ], Response::HTTP_OK);
        }

        $interaction = DB::transaction(function () use ($validated, $user, $client, $account, $contactResult, $officialCode, $managedAt, $fingerprint, $hasCommitment) {
            // Nunca inventar advisor_id para administradores/supervisores/analistas
            $advisorId = $user->isAdvisor() ? $user->advisor_id : null;

            $created = Interaction::create([
                'source_fingerprint' => $fingerprint,
                'managed_at' => $managedAt,
                'client_id' => $client->id,
                'client_account_id' => $account?->id,
                'advisor_id' => $advisorId,
                'created_by_user_id' => $user->id,
                'portfolio_id' => (int) $validated['portfolio_id'],
                'contact_result_id' => $contactResult->id,
                'document_number' => $client->document_number,
                'phone' => ! empty($validated['phone']) ? trim($validated['phone']) : $client->phone,
                'channel' => $validated['channel'],
                'duration_seconds' => 0,
                'observation' => trim($validated['observation']),
                'contact_type_raw' => $contactResult->official_contact_type ?? $contactResult->group?->name,
                'result_type_raw' => $officialCode,
                'commitment_date_raw' => $hasCommitment ? $validated['commitment_date'] : null,
                'commitment_amount_raw' => $hasCommitment ? number_format((float) $validated['commitment_amount'], 6, '.', '') : null,
                'next_call_at' => ! empty($validated['next_call_at']) ? Carbon::parse($validated['next_call_at'], 'America/Lima') : null,
                'advisor_name_raw' => $user->name,
                'source_system' => 'control_manual',
                'is_valid' => true,
                'is_demo' => false,
            ]);

            if ($hasCommitment && ! empty($validated['commitment_date']) && ! empty($validated['commitment_amount'])) {
                PaymentPromise::create([
                    'interaction_id' => $created->id,
                    'client_id' => $client->id,
                    'advisor_id' => $advisorId,
                    'portfolio_id' => (int) $validated['portfolio_id'],
                    'promise_date' => Carbon::parse($validated['commitment_date'])->toDateString(),
                    'amount' => number_format((float) $validated['commitment_amount'], 6, '.', ''),
                    'status' => 'pendiente',
                    'source_system' => 'control_manual',
                    'notes' => 'Compromiso confirmado en registro manual (no constituye pago efectivo).',
                    'is_demo' => false,
                ]);
            }

            AuditLog::create([
                'user_id' => $user->id,
                'action' => 'MANUAL_INTERACTION_CREATED',
                'entity_type' => Interaction::class,
                'entity_id' => $created->id,
                'new_values' => [
                    'portfolio_id' => (int) $validated['portfolio_id'],
                    'typification_code' => $officialCode,
                    'has_commitment' => $hasCommitment,
                ],
            ]);

            return $created;
        });

        $interaction->load(['client.accounts', 'clientAccount', 'advisor', 'createdBy', 'portfolio', 'contactResult.group']);

        return response()->json([
            'message' => 'Gestión registrada correctamente.',
            'data' => (new InteractionResource($interaction))->toArray($request),
        ], Response::HTTP_CREATED);
    }

    protected function buildFilteredQuery(Request $request): Builder
    {
        $user = $request->user();
        $isAdvisor = $user->isAdvisor();
        $advisorId = $isAdvisor ? $user->advisor_id : $request->query('advisor_id');

        $query = Interaction::query()->with([
            'client.accounts',
            'clientAccount',
            'advisor',
            'createdBy',
            'portfolio',
            'contactResult.group',
        ]);

        $includeDemo = ! app()->environment('production')
            && ($request->boolean('include_demo', false) || (app()->environment('testing') && ! Interaction::where('is_demo', false)->exists()));
        if (! $includeDemo) {
            $query->where('is_demo', false);
        }

        if ($advisorId && $advisorId !== 'ALL' && $advisorId !== 'todos') {
            $query->where('advisor_id', $advisorId);
        }

        if (($portfolioId = $request->query('portfolio_id')) && $portfolioId !== 'ALL' && $portfolioId !== 'todos') {
            $query->where('portfolio_id', $portfolioId);
        }

        if (($resultId = $request->query('contact_result_id')) && $resultId !== 'ALL') {
            $query->where('contact_result_id', $resultId);
        }

        if (($typCode = $request->query('typification_code')) && $typCode !== 'ALL') {
            $cleanCode = strtoupper(trim((string) $typCode));
            $query->whereHas('contactResult', fn ($q) => $q->where('code', $cleanCode));
        }

        if (($contactType = $request->query('contact_type')) && $contactType !== 'ALL') {
            $cleanType = OfficialTypificationCatalog::normalize((string) $contactType);
            $query->whereHas('contactResult', function ($q) use ($cleanType) {
                $q->where('official_contact_type', $cleanType)
                    ->orWhereHas('group', function ($gq) use ($cleanType) {
                        $legacyCode = match ($cleanType) {
                            OfficialTypificationCatalog::CONTACT_EFFECTIVE => 'CD',
                            OfficialTypificationCatalog::CONTACT_NON_EFFECTIVE => 'CI',
                            OfficialTypificationCatalog::CONTACT_NONE => 'NC',
                            default => $cleanType,
                        };
                        $gq->where('code', $legacyCode);
                    });
            });
        }

        if (($sourceSystem = $request->query('source_system')) && $sourceSystem !== 'ALL') {
            $query->where('source_system', trim((string) $sourceSystem));
        }

        if ($from = $request->query('from')) {
            try {
                $query->where('managed_at', '>=', Carbon::parse((string) $from)->startOfDay());
            } catch (\Throwable) {
            }
        }

        if ($to = $request->query('to')) {
            try {
                $query->where('managed_at', '<=', Carbon::parse((string) $to)->endOfDay());
            } catch (\Throwable) {
            }
        }

        if ($dni = trim((string) $request->query('dni', ''))) {
            $query->where('document_number', 'like', "%{$dni}%");
        }

        if ($clientName = trim((string) $request->query('client_name', ''))) {
            $query->whereHas('client', fn ($cq) => $cq->where('full_name', 'like', "%{$clientName}%"));
        }

        if ($accountNumber = trim((string) $request->query('account_number', ''))) {
            $query->where(function ($sub) use ($accountNumber) {
                $sub->whereHas('clientAccount', fn ($aq) => $aq->where('account_number', 'like', "%{$accountNumber}%"))
                    ->orWhereHas('client.accounts', fn ($aq) => $aq->where('account_number', 'like', "%{$accountNumber}%"));
            });
        }

        if ($phone = trim((string) $request->query('phone', ''))) {
            $query->where('phone', 'like', "%{$phone}%");
        }

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('document_number', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhereHas('client', fn ($cq) => $cq->where('full_name', 'like', "%{$search}%"))
                    ->orWhereHas('clientAccount', fn ($aq) => $aq->where('account_number', 'like', "%{$search}%"));
            });
        }

        return $query;
    }
}
