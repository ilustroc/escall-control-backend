<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\SystemParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminParameterController extends Controller
{
    /**
     * Lista todos los parámetros operativos del sistema.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isAdmin()) {
            return response()->json(['message' => 'Acceso denegado.'], Response::HTTP_FORBIDDEN);
        }

        $parameters = SystemParameter::orderBy('key', 'asc')->get()->map(function (SystemParameter $p) {
            return [
                'id' => (string) $p->id,
                'key' => $p->key,
                'value' => $p->value,
                'type' => $p->type,
                'description' => $p->description,
                'updatedAt' => $p->updated_at?->toIso8601String(),
            ];
        });

        return response()->json([
            'data' => $parameters,
        ]);
    }

    /**
     * Actualiza el valor de un parámetro del sistema.
     */
    public function update(int $id, Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isAdmin()) {
            return response()->json(['message' => 'Acceso denegado.'], Response::HTTP_FORBIDDEN);
        }

        $param = SystemParameter::findOrFail($id);

        $validated = $request->validate([
            'value' => 'required|string',
            'description' => 'nullable|string',
        ]);

        $oldValue = $param->value;
        $param->update([
            'value' => $validated['value'],
            'description' => $validated['description'] ?? $param->description,
        ]);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'PARAMETER_UPDATED',
            'entity_type' => SystemParameter::class,
            'entity_id' => $param->id,
            'old_values' => ['value' => $oldValue],
            'new_values' => ['value' => $param->value],
        ]);

        return response()->json([
            'message' => 'Parámetro actualizado exitosamente.',
            'data' => [
                'id' => (string) $param->id,
                'key' => $param->key,
                'value' => $param->value,
                'description' => $param->description,
            ],
        ]);
    }
}
