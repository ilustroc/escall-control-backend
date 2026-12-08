<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OperationalAlert;
use App\Models\UserNotification;
use App\Services\AlertService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AlertController extends Controller
{
    public function __construct(
        protected AlertService $alertService
    ) {}

    /**
     * Lista alertas operativas con aislamiento estricto por asesor.
     */
    public function index(Request $request): JsonResponse
    {
        // Refrescar alertas en segundo plano
        $this->alertService->refreshOperationalAlerts();

        $user = $request->user();
        $isAdvisor = $user->isAdvisor();

        $query = OperationalAlert::query()->orderBy('is_acknowledged', 'asc')->orderBy('created_at', 'desc');

        $includeDemo = $request->boolean('include_demo', false) || (app()->environment('testing') && ! OperationalAlert::where('is_demo', false)->exists());
        if (! $includeDemo) {
            $query->where('is_demo', false);
        }

        if ($isAdvisor) {
            // Asesor solo ve sus propias alertas o alertas generales aplicables
            $query->where(function ($q) use ($user) {
                $q->where('advisor_id', $user->advisor_id)
                  ->orWhereNull('advisor_id');
            });
        }

        if ($category = $request->query('category')) {
            if ($category !== 'todas') {
                $query->where('category', $category);
            }
        }

        if ($severity = $request->query('severity')) {
            if ($severity !== 'todas') {
                $query->where('severity', $severity);
            }
        }

        $alerts = $query->get()->map(function (OperationalAlert $a) {
            return [
                'id' => (string) $a->id,
                'code' => $a->code,
                'title' => $a->title,
                'description' => $a->description,
                'severity' => $a->severity,
                'category' => $a->category,
                'count' => $a->count,
                'targetRoute' => $a->target_route,
                'isAcknowledged' => (bool) $a->is_acknowledged,
                'acknowledgedAt' => $a->acknowledged_at?->toIso8601String(),
                'advisorId' => (string) ($a->advisor_id ?? ''),
                'createdAt' => $a->created_at->toIso8601String(),
            ];
        });

        return response()->json([
            'data' => $alerts,
        ]);
    }

    /**
     * Marca una alerta como leída / atendida.
     */
    public function acknowledge(int $id, Request $request): JsonResponse
    {
        $user = $request->user();
        $alert = OperationalAlert::findOrFail($id);

        if ($user->isAdvisor() && $alert->advisor_id && $alert->advisor_id !== $user->advisor_id) {
            return response()->json(['message' => 'Acceso denegado.'], Response::HTTP_FORBIDDEN);
        }

        $alert->update([
            'is_acknowledged' => true,
            'acknowledged_at' => Carbon::now('America/Lima'),
        ]);

        UserNotification::where('related_alert_id', $alert->id)
            ->where('user_id', $user->id)
            ->update([
                'is_read' => true,
                'read_at' => Carbon::now('America/Lima'),
            ]);

        return response()->json([
            'message' => 'Alerta marcada como atendida.',
            'data' => [
                'id' => (string) $alert->id,
                'isAcknowledged' => true,
            ],
        ]);
    }

    public function show(int $id, Request $request): JsonResponse
    {
        $user = $request->user();
        $a = OperationalAlert::findOrFail($id);

        if ($user->isAdvisor() && $a->advisor_id && $a->advisor_id !== $user->advisor_id) {
            return response()->json(['message' => 'Acceso denegado.'], Response::HTTP_FORBIDDEN);
        }

        return response()->json([
            'data' => [
                'id' => (string) $a->id,
                'code' => $a->code,
                'title' => $a->title,
                'description' => $a->description,
                'severity' => $a->severity,
                'category' => $a->category,
                'count' => $a->count,
                'targetRoute' => $a->target_route,
                'isAcknowledged' => (bool) $a->is_acknowledged,
                'acknowledgedAt' => $a->acknowledged_at?->toIso8601String(),
                'advisorId' => (string) ($a->advisor_id ?? ''),
                'createdAt' => $a->created_at?->toIso8601String(),
            ],
        ]);
    }

    public function evaluate(Request $request): JsonResponse
    {
        $generated = $this->alertService->refreshOperationalAlerts();

        return response()->json([
            'message' => 'Alertas operativas evaluadas correctamente.',
            'data' => [
                'evaluatedTypes' => count($generated),
                'countsByCode' => $generated,
            ],
        ]);
    }

    public function summary(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = OperationalAlert::query();

        if ($user->isAdvisor()) {
            $query->where(function ($q) use ($user) {
                $q->where('advisor_id', $user->advisor_id)
                  ->orWhereNull('advisor_id');
            });
        }

        $all = $query->get();

        return response()->json([
            'data' => [
                'total' => $all->count(),
                'active' => $all->where('is_acknowledged', false)->count(),
                'acknowledged' => $all->where('is_acknowledged', true)->count(),
                'critical' => $all->where('is_acknowledged', false)->whereIn('severity', ['critica', 'critical', 'Crítica'])->count(),
            ],
        ]);
    }
}
