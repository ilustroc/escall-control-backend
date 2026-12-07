<?php

namespace App\Services;

use App\Models\Assignment;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guardia de aislamiento estricto para entorno productivo (local o production_readonly):
 * - Bloquea con HTTP 403 a asesores sin advisor_id o sin asignaciones autorizadas.
 * - Bloquea con HTTP 403 a cuentas académicas/demo (@demo.test) en APP_ENV=production.
 */
class AdvisorScopeGuard
{
    public static function denyIfUnauthorized(?User $user): ?JsonResponse
    {
        if (! $user || ! $user->active) {
            return response()->json([
                'message' => 'Acceso denegado: cuenta inactiva o no autenticada.',
            ], Response::HTTP_FORBIDDEN);
        }

        if (app()->environment('production')) {
            if (str_ends_with(strtolower((string) $user->email), '@demo.test')) {
                return response()->json([
                    'message' => 'Acceso denegado: las cuentas de demostración no están autorizadas en producción.',
                ], Response::HTTP_FORBIDDEN);
            }

            if ($user->isAdvisor()) {
                $advisorId = $user->advisor_id;
                if (! $advisorId || ! Assignment::where('advisor_id', $advisorId)->exists()) {
                    return response()->json([
                        'message' => 'Acceso denegado: el asesor no cuenta con un advisor_id ni asignaciones autorizadas en producción.',
                    ], Response::HTTP_FORBIDDEN);
                }
            }
        }

        return null;
    }
}
