<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AdvisorAndUserSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(AdvisorAndUserSeeder::class);
    }

    /**
     * Prueba inicio de sesión exitoso con credenciales oficiales.
     */
    public function test_login_successful_returns_token_and_user_profile(): void
    {
        $response = $this->postJson('/api/auth/login', [
            'email' => 'admin@escall.pe',
            'password' => 'Demo2026*',
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'token',
                'user' => [
                    'id',
                    'name',
                    'email',
                    'role',
                    'status',
                    'advisorId',
                    'advisorName',
                ],
            ]);

        $this->assertSame('administrador', $response->json('user.role'));
        $this->assertNotEmpty($response->json('token'));
    }

    /**
     * Prueba login del rol Asesor incluyendo su advisorId asociado.
     */
    public function test_advisor_login_includes_advisor_id(): void
    {
        $response = $this->postJson('/api/auth/login', [
            'email' => 'asesor@escall.pe',
            'password' => 'Demo2026*',
        ]);

        $response->assertStatus(200);
        $this->assertSame('asesor', $response->json('user.role'));
        $this->assertSame('1', $response->json('user.advisorId'));
        $this->assertSame('Juan Perez', $response->json('user.advisorName'));
    }

    /**
     * Prueba fallo de autenticación con contraseña incorrecta.
     */
    public function test_login_fails_with_invalid_password(): void
    {
        $response = $this->postJson('/api/auth/login', [
            'email' => 'admin@escall.pe',
            'password' => 'WrongPassword123*',
        ]);

        $response->assertStatus(401)
            ->assertJson(['message' => 'Credenciales inválidas. Verifique su correo y contraseña.']);
    }

    /**
     * Prueba fallo de autenticación con usuario inexistente.
     */
    public function test_login_fails_with_nonexistent_user(): void
    {
        $response = $this->postJson('/api/auth/login', [
            'email' => 'desconocido@escall.pe',
            'password' => 'Demo2026*',
        ]);

        $response->assertStatus(401);
    }

    /**
     * Prueba que las rutas protegidas rechacen peticiones sin token (401).
     */
    public function test_protected_routes_require_authentication(): void
    {
        $response = $this->getJson('/api/auth/me');
        $response->assertStatus(401);
    }

    /**
     * Prueba que /api/auth/me retorne el usuario autenticado con Bearer token.
     */
    public function test_auth_me_returns_current_user(): void
    {
        $user = User::where('email', 'supervisor@escall.pe')->first();
        $token = $user->createToken('test-token')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/auth/me');

        $response->assertStatus(200)
            ->assertJson([
                'user' => [
                    'email' => 'supervisor@escall.pe',
                    'role' => 'supervisor',
                ],
            ]);
    }

    /**
     * Prueba logout revocando el token activo.
     */
    public function test_logout_revokes_token(): void
    {
        $user = User::where('email', 'admin@escall.pe')->first();
        $token = $user->createToken('test-token')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/auth/logout');

        $response->assertStatus(200)
            ->assertJson(['message' => 'Sesión cerrada exitosamente.']);

        // Olvidar guard en memoria para forzar autenticación desde base de datos
        $this->app['auth']->forgetGuards();

        // El token ya no debe ser válido en BD
        $afterLogout = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/auth/me');

        $afterLogout->assertStatus(401);
    }
}
