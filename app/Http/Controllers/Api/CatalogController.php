<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Advisor;
use App\Models\ContactGroup;
use App\Models\ContactResult;
use App\Models\Portfolio;
use App\Services\Production\ProductionReadRepository;
use App\Support\OfficialTypificationCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CatalogController extends Controller
{
    public function __construct(
        protected ProductionReadRepository $prodRead
    ) {}

    /**
     * Retorna las carteras activas y sus entidades bancarias.
     */
    public function carteras(Request $request): JsonResponse
    {
        if ($this->prodRead->isProductionReadOnlyMode()) {
            return response()->json([
                'data' => $this->prodRead->getCarteras(),
                'meta' => ['source' => 'production_readonly'],
            ]);
        }
        $query = Portfolio::with('entity')->where('active', true);
        if ($type = $request->query('type')) {
            $query->where('type', $type);
        }
        if ($request->boolean('exclude_demo')) {
            $query->whereNotIn('code', ['CARTERA_A', 'CARTERA_B', 'CARTERA_C']);
        }

        $portfolios = $query->get()
            ->map(function (Portfolio $p) {
                return [
                    'id' => (string) $p->id,
                    'code' => $p->code,
                    'name' => $p->name,
                    'type' => $p->type,
                    'internalPortfolioId' => $p->internal_portfolio_id ? (string) $p->internal_portfolio_id : null,
                    'description' => $p->description,
                    'entityId' => $p->entity_id ? (string) $p->entity_id : null,
                    'entityName' => $p->entity?->name,
                    'entityCode' => $p->entity?->code,
                ];
            });

        return response()->json([
            'data' => $portfolios,
        ]);
    }

    /**
     * Retorna el catálogo de asesores activos.
     */
    public function asesores(Request $request): JsonResponse
    {
        $user = $request->user();

        $query = Advisor::where('active', true);

        // Si el usuario es asesor, puede ver su propio registro o el listado general según permisos
        // Para filtros de supervisor/analista/admin se retorna el listado completo
        $advisors = $query->get()->map(function (Advisor $a) {
            return [
                'id' => (string) $a->id,
                'code' => $a->code,
                'name' => $a->name,
                'email' => $a->email,
                'portfolioName' => $a->portfolio_name,
                'status' => $a->active ? 'activo' : 'inactivo',
            ];
        });

        return response()->json([
            'data' => $advisors,
        ]);
    }

    /**
     * Retorna los 4 grupos y las 15 tipificaciones oficiales.
     */
    public function tipificaciones(Request $request): JsonResponse
    {
        if ($this->prodRead->isProductionReadOnlyMode()) {
            return response()->json([
                'data' => $this->prodRead->getTipificaciones(),
                'meta' => ['source' => 'production_readonly'],
            ]);
        }

        if ($request->boolean('official', false)) {
            $codeToId = ContactResult::whereIn('code', array_keys(OfficialTypificationCatalog::PALETTE))
                ->pluck('id', 'code')
                ->map(fn ($v) => (int) $v)
                ->all();

            return response()->json([
                'data' => OfficialTypificationCatalog::groupedForApi($codeToId),
                'meta' => ['source' => 'official_palette_17'],
            ]);
        }
        $groups = ContactGroup::with(['results' => function ($q) {
            $q->orderBy('id');
        }])->orderBy('display_order')->get();

        $data = $groups->map(function (ContactGroup $g) {
            return [
                'id' => $g->id,
                'code' => $g->code,
                'name' => $g->name,
                'order' => $g->display_order,
                'results' => $g->results->map(function (ContactResult $r) {
                    return [
                        'id' => $r->id,
                        'code' => $r->code,
                        'name' => $r->name,
                        'isEffectiveContact' => (bool) $r->is_effective_contact,
                        'generatesPromise' => (bool) $r->generates_promise,
                    ];
                }),
            ];
        });

        $flatResults = ContactResult::with('group')->orderBy('id')->get()->map(function (ContactResult $r) {
            return [
                'id' => $r->id,
                'code' => $r->code,
                'name' => $r->name,
                'groupId' => $r->contact_group_id,
                'groupCode' => $r->group?->code,
                'groupName' => $r->group?->name,
                'isEffectiveContact' => (bool) $r->is_effective_contact,
                'generatesPromise' => (bool) $r->generates_promise,
            ];
        });

        return response()->json([
            'groups' => $data,
            'results' => $flatResults,
        ]);
    }
}
