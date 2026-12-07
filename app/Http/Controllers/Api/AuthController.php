<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /**
     * Inicia sesión y genera un Bearer token personal con Laravel Sanctum.
     */
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $user = User::with(['role', 'advisor'])->where('email', trim(strtolower($validated['email'])))->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            return response()->json([
                'message' => 'Credenciales inválidas. Verifique su correo y contraseña.',
            ], 401);
        }

        if (! $user->active) {
            return response()->json([
                'message' => 'Su cuenta se encuentra inactiva. Contacte al Administrador.',
            ], 403);
        }

        $user->update([
            'last_login_at' => Carbon::now('America/Lima'),
        ]);

        // Revocar tokens previos del usuario para mantener una única sesión activa segura si se prefiere,
        // o crear nuevo token
        $token = $user->createToken('escall-control-spa')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => $this->formatUser($user),
        ]);
    }

    /**
     * Cierra la sesión activa revocando el token de acceso actual.
     */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json([
            'message' => 'Sesión cerrada exitosamente.',
        ]);
    }

    /**
     * Obtiene el perfil del usuario autenticado.
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user()->load(['role', 'advisor']);

        return response()->json([
            'user' => $this->formatUser($user),
        ]);
    }

    /**
     * Formatea el usuario para la respuesta JSON consumida por React.
     */
    protected function formatUser(User $user): array
    {
        $roleName = strtolower((string) ($user->role?->name ?? 'asesor'));

        $permissionsByRole = [
            'administrador' => [
                'Consultar clientes',
                'Administrar usuarios',
                'Configurar parámetros',
                'Administrar plantillas',
                'Importar archivos',
                'Acceder al centro de control',
                'Consultar rendimiento de asesores',
                'Generar reportes',
                'Gestionar alertas',
                'Administrar integraciones',
            ],
            'supervisor' => [
                'Consultar clientes',
                'Administrar plantillas',
                'Acceder al centro de control',
                'Consultar rendimiento de asesores',
                'Generar reportes',
                'Gestionar alertas',
            ],
            'analista' => [
                'Consultar clientes',
                'Importar archivos',
                'Acceder al centro de control',
                'Consultar rendimiento de asesores',
                'Generar reportes',
                'Gestionar alertas',
            ],
            'asesor' => [
                'Consultar clientes asignados',
                'Gestionar alertas',
            ],
        ];

        return [
            'id' => (string) $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role?->name ?? 'asesor',
            'status' => $user->active ? 'activo' : 'inactivo',
            'advisorId' => $user->advisor_id ? (string) $user->advisor_id : null,
            'advisorName' => $user->advisor?->name,
            'lastLogin' => $user->last_login_at?->toIso8601String(),
            'permissions' => $permissionsByRole[$roleName] ?? $permissionsByRole['asesor'],
        ];
    }
}
