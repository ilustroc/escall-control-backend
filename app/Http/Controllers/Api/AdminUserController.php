<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Advisor;
use App\Models\AuditLog;
use App\Models\Interaction;
use App\Models\Portfolio;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class AdminUserController extends Controller
{
    /**
     * Listado completo de usuarios, roles, asesores y carteras autorizadas.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isAdmin()) {
            return response()->json(['message' => 'Acceso restringido a Administradores.'], Response::HTTP_FORBIDDEN);
        }

        $users = User::with(['role', 'advisor'])->orderBy('name', 'asc')->get()->map(fn (User $u) => $this->formatUser($u));

        $roles = Role::where('name', '!=', 'gerencia')->get()->map(function (Role $r) {
            return [
                'id' => (string) $r->id,
                'slug' => $r->name,
                'name' => $r->display_name,
                'description' => $r->description,
            ];
        });

        $advisors = Advisor::where('active', true)->orderBy('name')->get()->map(fn (Advisor $a) => [
            'id' => (string) $a->id,
            'code' => $a->code,
            'name' => $a->name,
            'email' => $a->email,
            'portfolioName' => $a->portfolio_name ?? '',
            'isDemo' => (bool) ($a->is_demo ?? false),
        ]);

        $portfolios = Portfolio::where('active', true)
            ->whereNotIn('code', ['CARTERA_A', 'CARTERA_B', 'CARTERA_C'])
            ->orderBy('name')
            ->get(['id', 'code', 'name'])
            ->map(fn (Portfolio $p) => [
                'id' => (string) $p->id,
                'code' => $p->code,
                'name' => $p->name,
            ]);

        return response()->json([
            'data' => $users,
            'roles' => $roles,
            'advisors' => $advisors,
            'portfolios' => $portfolios,
        ]);
    }

    /**
     * Crea un nuevo usuario y opcionalmente su perfil de asesor autorizado (sin asignar clientes reales automáticamente).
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
            'role_id' => 'nullable|exists:roles,id',
            'role' => 'nullable|string|max:50',
            'advisor_id' => 'nullable|exists:advisors,id',
            'portfolio_name' => 'nullable|string|max:120',
            'create_advisor_profile' => 'nullable|boolean',
            'active' => 'boolean',
        ]);

        $roleId = $this->resolveRoleId($validated['role_id'] ?? null, $validated['role'] ?? null);
        if (! $roleId) {
            return response()->json(['message' => 'Debe especificar un rol válido.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $advisorId = $validated['advisor_id'] ?? null;
        $roleModel = Role::find($roleId);

        if (! $advisorId && ! empty($validated['create_advisor_profile']) && $roleModel && $roleModel->name === Role::ADVISOR) {
            $advisor = $this->createAuthorizedAdvisor(
                name: trim($validated['name']),
                email: mb_strtolower(trim($validated['email'])),
                portfolioName: $validated['portfolio_name'] ?? null
            );
            $advisorId = $advisor->id;
        } elseif ($advisorId && ! empty($validated['portfolio_name'])) {
            Advisor::where('id', $advisorId)->update(['portfolio_name' => trim($validated['portfolio_name'])]);
        }

        $newUser = User::create([
            'name' => trim($validated['name']),
            'email' => mb_strtolower(trim($validated['email'])),
            'password' => Hash::make($validated['password']),
            'role_id' => $roleId,
            'advisor_id' => $advisorId,
            'active' => $validated['active'] ?? true,
        ]);
        $newUser->load(['role', 'advisor']);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'USER_CREATED',
            'entity_type' => User::class,
            'entity_id' => $newUser->id,
            'new_values' => [
                'email' => $newUser->email,
                'role_id' => $newUser->role_id,
                'advisor_id' => $newUser->advisor_id,
            ],
        ]);

        return response()->json([
            'message' => 'Usuario registrado exitosamente.',
            'data' => $this->formatUser($newUser),
        ], Response::HTTP_CREATED);
    }

    /**
     * Actualiza perfil, rol, cartera y vínculo de asesor de un usuario.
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
            'role_id' => 'nullable|exists:roles,id',
            'role' => 'nullable|string|max:50',
            'advisor_id' => 'nullable|exists:advisors,id',
            'portfolio_name' => 'nullable|string|max:120',
            'create_advisor_profile' => 'nullable|boolean',
            'active' => 'boolean',
        ]);

        $roleId = $this->resolveRoleId($validated['role_id'] ?? null, $validated['role'] ?? null) ?? $targetUser->role_id;
        $advisorId = array_key_exists('advisor_id', $validated) ? $validated['advisor_id'] : $targetUser->advisor_id;

        $roleModel = Role::find($roleId);
        if (! $advisorId && ! empty($validated['create_advisor_profile']) && $roleModel && $roleModel->name === Role::ADVISOR) {
            $advisor = $this->createAuthorizedAdvisor(
                name: trim($validated['name']),
                email: mb_strtolower(trim($validated['email'])),
                portfolioName: $validated['portfolio_name'] ?? null
            );
            $advisorId = $advisor->id;
        } elseif ($advisorId && ! empty($validated['portfolio_name'])) {
            Advisor::where('id', $advisorId)->update(['portfolio_name' => trim($validated['portfolio_name'])]);
        }

        $dataToUpdate = [
            'name' => trim($validated['name']),
            'email' => mb_strtolower(trim($validated['email'])),
            'role_id' => $roleId,
            'advisor_id' => $advisorId,
            'active' => $validated['active'] ?? $targetUser->active,
        ];

        if (! empty($validated['password'])) {
            $dataToUpdate['password'] = Hash::make($validated['password']);
        }

        $targetUser->update($dataToUpdate);
        $targetUser->load(['role', 'advisor']);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'USER_UPDATED',
            'entity_type' => User::class,
            'entity_id' => $targetUser->id,
            'new_values' => [
                'email' => $targetUser->email,
                'role_id' => $targetUser->role_id,
                'advisor_id' => $targetUser->advisor_id,
                'active' => $targetUser->active,
            ],
        ]);

        return response()->json([
            'message' => 'Usuario actualizado correctamente.',
            'data' => $this->formatUser($targetUser),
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
        if (! $targetUser->active) {
            $targetUser->tokens()->delete();
        }

        AuditLog::create([
            'user_id' => $user->id,
            'action' => $targetUser->active ? 'USER_ACTIVATED' : 'USER_DEACTIVATED',
            'entity_type' => User::class,
            'entity_id' => $targetUser->id,
            'new_values' => ['active' => (bool) $targetUser->active],
        ]);

        return response()->json([
            'message' => $targetUser->active ? 'Usuario activado.' : 'Usuario desactivado.',
            'data' => [
                'id' => (string) $targetUser->id,
                'active' => (bool) $targetUser->active,
                'status' => $targetUser->active ? 'activo' : 'inactivo',
            ],
        ]);
    }

    /**
     * Restablece la contraseña de un usuario y revoca sus tokens activos.
     */
    public function resetPassword(int $id, Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isAdmin()) {
            return response()->json(['message' => 'Acceso denegado.'], Response::HTTP_FORBIDDEN);
        }

        $targetUser = User::findOrFail($id);
        $validated = $request->validate([
            'password' => 'nullable|string|min:8|max:120',
        ]);

        $newPassword = ! empty($validated['password'])
            ? (string) $validated['password']
            : 'Escall#' . Str::upper(Str::random(4)) . random_int(100, 999);

        $targetUser->update([
            'password' => Hash::make($newPassword),
        ]);
        $targetUser->tokens()->delete();

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'USER_PASSWORD_RESET',
            'entity_type' => User::class,
            'entity_id' => $targetUser->id,
            'new_values' => ['tokens_revoked' => true],
        ]);

        return response()->json([
            'message' => 'Contraseña restablecida y sesiones anteriores revocadas.',
            'data' => [
                'userId' => (string) $targetUser->id,
                'temporaryPassword' => empty($validated['password']) ? $newPassword : null,
            ],
        ]);
    }

    /**
     * Consulta actividad auditada y volumen operativo de un usuario.
     */
    public function activity(int $id, Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isAdmin()) {
            return response()->json(['message' => 'Acceso denegado.'], Response::HTTP_FORBIDDEN);
        }

        $targetUser = User::with(['role', 'advisor'])->findOrFail($id);

        $logs = AuditLog::where(function ($q) use ($targetUser) {
            $q->where('user_id', $targetUser->id)
              ->orWhere(function ($q2) use ($targetUser) {
                  $q2->where('entity_type', User::class)
                     ->where('entity_id', $targetUser->id);
              });
        })
            ->orderByDesc('created_at')
            ->limit(25)
            ->get()
            ->map(fn (AuditLog $log) => [
                'id' => (string) $log->id,
                'action' => $log->action,
                'createdAt' => $log->created_at?->timezone('America/Lima')->format('Y-m-d H:i:s'),
                'details' => $log->new_values,
            ]);

        $interactionsCount = Interaction::where(function ($q) use ($targetUser) {
            $q->where('created_by_user_id', $targetUser->id);
            if ($targetUser->advisor_id) {
                $q->orWhere('advisor_id', $targetUser->advisor_id);
            }
        })->count();

        return response()->json([
            'data' => [
                'user' => $this->formatUser($targetUser),
                'interactionsCount' => $interactionsCount,
                'lastLoginAt' => $targetUser->last_login_at?->timezone('America/Lima')->format('Y-m-d H:i:s'),
                'auditLogs' => $logs,
            ],
        ]);
    }

    /**
     * Crea un perfil de asesor operativo autorizado por el Administrador.
     */
    public function storeAdvisor(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isAdmin()) {
            return response()->json(['message' => 'Acceso denegado.'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'email' => 'required|email|unique:advisors,email|max:150',
            'code' => 'nullable|string|max:40|unique:advisors,code',
            'portfolio_name' => 'nullable|string|max:120',
        ]);

        $advisor = $this->createAuthorizedAdvisor(
            name: trim($validated['name']),
            email: mb_strtolower(trim($validated['email'])),
            portfolioName: $validated['portfolio_name'] ?? null,
            code: $validated['code'] ?? null
        );

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'ADVISOR_CREATED',
            'entity_type' => Advisor::class,
            'entity_id' => $advisor->id,
            'new_values' => ['code' => $advisor->code, 'portfolio' => $advisor->portfolio_name],
        ]);

        return response()->json([
            'message' => 'Asesor operativo creado correctamente.',
            'data' => [
                'id' => (string) $advisor->id,
                'code' => $advisor->code,
                'name' => $advisor->name,
                'email' => $advisor->email,
                'portfolioName' => $advisor->portfolio_name ?? '',
            ],
        ], Response::HTTP_CREATED);
    }

    private function createAuthorizedAdvisor(string $name, string $email, ?string $portfolioName, ?string $code = null): Advisor
    {
        $existing = Advisor::where('email', $email)->first();
        if ($existing) {
            return $existing;
        }

        $finalCode = $code ?: 'ADV-' . strtoupper(Str::random(6));
        return Advisor::create([
            'code' => $finalCode,
            'name' => $name,
            'normalized_name' => mb_strtoupper($name),
            'email' => $email,
            'portfolio_name' => $portfolioName ? trim($portfolioName) : 'Operación general',
            'active' => true,
            'is_demo' => false,
        ]);
    }

    private function resolveRoleId(?int $roleId, ?string $roleSlug): ?int
    {
        if ($roleId) {
            return $roleId;
        }
        if (! $roleSlug) {
            return null;
        }

        $norm = mb_strtolower(trim($roleSlug));
        $map = [
            'administrador' => Role::ADMIN,
            'admin' => Role::ADMIN,
            'supervisor' => Role::SUPERVISOR,
            'analista' => Role::ANALYST,
            'analyst' => Role::ANALYST,
            'asesor' => Role::ADVISOR,
            'advisor' => Role::ADVISOR,
        ];
        $target = $map[$norm] ?? $norm;

        return Role::where('name', $target)->value('id');
    }

    private function formatUser(User $u): array
    {
        return [
            'id' => (string) $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'role' => $u->role?->name ?? 'asesor',
            'roleName' => $u->role?->display_name ?? 'Asesor',
            'roleId' => (string) ($u->role_id ?? ''),
            'advisorId' => (string) ($u->advisor_id ?? ''),
            'advisorName' => $u->advisor?->name ?? '',
            'portfolioName' => $u->advisor?->portfolio_name ?? ($u->role?->name === Role::ADMIN ? 'Todas las carteras' : 'General'),
            'active' => (bool) $u->active,
            'status' => $u->active ? 'activo' : 'inactivo',
            'lastLogin' => $u->last_login_at?->timezone('America/Lima')->toIso8601String(),
            'createdAt' => $u->created_at?->timezone('America/Lima')->toIso8601String(),
        ];
    }
}
