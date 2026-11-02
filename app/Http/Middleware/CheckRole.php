<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckRole
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     * @param  string  ...$roles
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'No autenticado'], Response::HTTP_UNAUTHORIZED);
        }

        $userRole = $user->role?->name;

        if (! in_array($userRole, $roles, true)) {
            return response()->json([
                'message' => 'Acceso denegado: su rol no tiene permisos para esta acción.',
            ], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
