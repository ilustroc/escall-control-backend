<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\Response;

class AdminUserController extends Controller
{
    /**
     * Listado de usuarios del sistema.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isAdmin()) {
            return response()->json(['message' => 'Acceso restringido a Administradores.'], Response::HTTP_FORBIDDEN);
        }

        $users = User::with(['role', 'advisor'])->orderBy('name', 'asc')->get()->map(function (User $u) {
            return [
                'id' => (string) $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->role?->name ?? 'asesor',
                'roleName' => $u->role?->display_name ?? 'Asesor',
                'roleId' => (string) ($u->role_id ?? ''),
                'advisorId' => (string) ($u->advisor_id ?? ''),
                'advisorName' => $u->advisor?->name ?? '',
                'active' => (bool) $u->active,
                'status' => $u->active ? 'activo' : 'inactivo',
                'createdAt' => $u->created_at?->toIso8601String(),
            ];
        });

        $roles = Role::where('name', '!=', 'gerencia')->get()->map(function (Role $r) {
            return [
                'id' => (string) $r->id,
                'slug' => $r->name,
                'name' => $r->display_name,
                'description' => $r->description,
            ];
        });

        return response()->json([
            'data' => $users,
            'roles' => $roles,
        ]);
    }

    /**
     * Crea un nuevo usuario en la plataforma.
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isAdmin()) {
            return response()->json(['message' => 'Acceso denegado.'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'email' => 'required|email|unique:users,email|max:150',
            'password' => 'required|string|min:8',
            'role_id' => 'required|exists:roles,id',
            'advisor_id' => 'nullable|exists:advisors,id',
            'active' => 'boolean',
        ]);

        $newUser = User::create([
            'name' => trim($validated['name']),
            'email' => mb_strtolower(trim($validated['email'])),
            'password' => Hash::make($validated['password']),
            'role_id' => $validated['role_id'],
            'advisor_id' => $validated['advisor_id'] ?? null,
            'active' => $validated['active'] ?? true,
        ]);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'USER_CREATED',
            'entity_type' => User::class,
            'entity_id' => $newUser->id,
            'new_values' => [
                'email' => $newUser->email,
                'role_id' => $newUser->role_id,
            ],
        ]);

        return response()->json([
            'message' => 'Usuario registrado exitosamente.',
            'data' => [
                'id' => (string) $newUser->id,
                'name' => $newUser->name,
                'email' => $newUser->email,
                'role' => $newUser->role?->name ?? 'asesor',
                'active' => (bool) $newUser->active,
            ],
        ], Response::HTTP_CREATED);
    }

    /**
     * Actualiza datos de un usuario.
     */
    public function update(int $id, Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isAdmin()) {
            return response()->json(['message' => 'Acceso denegado.'], Response::HTTP_FORBIDDEN);
        }

        $targetUser = User::findOrFail($id);

        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'email' => "required|email|unique:users,email,{$id}|max:150",
            'password' => 'nullable|string|min:8',
            'role_id' => 'required|exists:roles,id',
            'advisor_id' => 'nullable|exists:advisors,id',
            'active' => 'boolean',
        ]);

        $dataToUpdate = [
            'name' => trim($validated['name']),
            'email' => mb_strtolower(trim($validated['email'])),
            'role_id' => $validated['role_id'],
            'advisor_id' => $validated['advisor_id'] ?? null,
            'active' => $validated['active'] ?? $targetUser->active,
        ];

        if (! empty($validated['password'])) {
            $dataToUpdate['password'] = Hash::make($validated['password']);
        }

        $targetUser->update($dataToUpdate);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'USER_UPDATED',
            'entity_type' => User::class,
            'entity_id' => $targetUser->id,
            'new_values' => [
                'email' => $targetUser->email,
                'role_id' => $targetUser->role_id,
                'active' => $targetUser->active,
            ],
        ]);

        return response()->json([
            'message' => 'Usuario actualizado correctamente.',
            'data' => [
                'id' => (string) $targetUser->id,
                'name' => $targetUser->name,
                'email' => $targetUser->email,
                'role' => $targetUser->role?->name ?? 'asesor',
                'active' => (bool) $targetUser->active,
            ],
        ]);
    }

    /**
     * Activa o desactiva la cuenta de un usuario.
     */
    public function toggleStatus(int $id, Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isAdmin()) {
            return response()->json(['message' => 'Acceso denegado.'], Response::HTTP_FORBIDDEN);
        }

        $targetUser = User::findOrFail($id);
        if ($targetUser->id === $user->id) {
            return response()->json(['message' => 'No puedes desactivar tu propia cuenta.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $targetUser->update(['active' => ! $targetUser->active]);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'USER_STATUS_TOGGLED',
            'entity_type' => User::class,
            'entity_id' => $targetUser->id,
            'new_values' => ['active' => $targetUser->active],
        ]);

        return response()->json([
            'message' => 'Estado del usuario actualizado.',
            'data' => [
                'id' => (string) $targetUser->id,
                'active' => (bool) $targetUser->active,
                'status' => $targetUser->active ? 'activo' : 'inactivo',
            ],
        ]);
    }
}
