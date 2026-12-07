<?php

namespace Tests\Feature;

use App\Models\OperationalAlert;
use App\Models\Role;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\DatabaseGuard;
use App\Services\ILovePdfService;
use Database\Seeders\AdvisorAndUserSeeder;
use Database\Seeders\IhmUniversitySeeder;
use Database\Seeders\PortfolioSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class FullStackIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([
            RoleSeeder::class,
            AdvisorAndUserSeeder::class,
            PortfolioSeeder::class,
            IhmUniversitySeeder::class,
        ]);
    }

    public function test_health_endpoint_returns_non_sensitive_technical_status(): void
    {
        $response = $this->getJson('/api/health');

        $response->assertOk()
            ->assertJson([
                'status' => 'ok',
                'database' => 'connected',
                'databaseGuard' => true,
                'phpwordAvailable' => true,
                'ilovepdfConfigured' => false,
            ]);
    }

    public function test_database_guard_passes_on_sqlite_testing_environment(): void
    {
        $db = DatabaseGuard::assertSafeDatabase();
        $this->assertNotEmpty($db);
    }

    public function test_auth_login_returns_spanish_permissions_and_revokes_token_on_logout(): void
    {
        $login = $this->postJson('/api/auth/login', [
            'email' => 'admin@demo.test',
            'password' => 'EscallDemo2026!',
        ]);

        $login->assertOk()
            ->assertJsonPath('user.name', 'Fernando Quiñones')
            ->assertJsonStructure(['token', 'user' => ['id', 'name', 'email', 'role', 'permissions']]);

        $permissions = $login->json('user.permissions');
        $this->assertContains('Consultar clientes', $permissions);
        $this->assertContains('Administrar usuarios', $permissions);

        $token = $login->json('token');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('user.email', 'admin@demo.test');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/auth/logout')
            ->assertOk();

        // Confirm token was deleted from personal_access_tokens
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_inactive_user_cannot_login(): void
    {
        $role = Role::where('name', Role::ANALYST)->first();
        User::create([
            'name' => 'Usuario Inactivo',
            'email' => 'inactivo@demo.test',
            'role_id' => $role->id,
            'password' => Hash::make('EscallDemo2026!'),
            'active' => false,
        ]);

        $this->postJson('/api/auth/login', [
            'email' => 'inactivo@demo.test',
            'password' => 'EscallDemo2026!',
        ])->assertStatus(403);
    }

    public function test_alerts_summary_show_and_ack_syncs_with_notifications(): void
    {
        $admin = User::where('email', 'admin@demo.test')->firstOrFail();

        $alert = OperationalAlert::create([
            'code' => 'ALT-TEST-01',
            'title' => 'Promesa vencida de prueba',
            'description' => 'Detalle de alerta sintética.',
            'severity' => 'critica',
            'category' => 'promesas',
            'count' => 1,
            'target_route' => '/promesas-pago',
            'is_acknowledged' => false,
            'is_demo' => false,
        ]);

        UserNotification::create([
            'user_id' => $admin->id,
            'category' => 'promise',
            'category_label' => 'Promesas',
            'title' => 'Promesa vencida',
            'message' => 'Requiere atención.',
            'related_path' => '/promesas-pago',
            'related_alert_id' => $alert->id,
            'is_read' => false,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/alerts/summary')
            ->assertOk()
            ->assertJsonPath('data.active', 1);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/alerts/{$alert->id}")
            ->assertOk()
            ->assertJsonPath('data.code', 'ALT-TEST-01');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/alerts/{$alert->id}/ack")
            ->assertOk()
            ->assertJsonPath('data.isAcknowledged', true);

        $this->assertDatabaseHas('user_notifications', [
            'related_alert_id' => $alert->id,
            'is_read' => true,
        ]);
    }

    public function test_notifications_endpoints_and_preferences(): void
    {
        $admin = User::where('email', 'admin@demo.test')->firstOrFail();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonStructure(['data']);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('unreadCount', 1);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/notifications/read-all')
            ->assertOk();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('unreadCount', 0);

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/notifications/preferences', ['promisesDue' => false])
            ->assertOk()
            ->assertJsonPath('data.promisesDue', false);
    }

    public function test_phpword_docx_generation_download_and_ilovepdf_unconfigured_handling(): void
    {
        $admin = User::where('email', 'admin@demo.test')->firstOrFail();

        $templates = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/templates')
            ->assertOk()
            ->json('data');

        $this->assertNotEmpty($templates);
        $templateId = (int) $templates[0]['id'];

        // 1. Real PHPWord DOCX generation
        $genDocx = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/documents/generate', [
                'templateId' => $templateId,
                'format' => 'DOCX',
            ]);

        $genDocx->assertStatus(201)
            ->assertJsonPath('data.format', 'DOCX')
            ->assertJsonPath('data.engine', 'PHPWord')
            ->assertJsonPath('data.status', 'Completado');

        $docId = $genDocx->json('data.id');

        // 2. Authorized binary download
        $download = $this->actingAs($admin, 'sanctum')
            ->get("/api/documents/{$docId}/download");
        $download->assertOk();

        // 3. Requesting PDF when iLovePDF is unconfigured must return 503 with honest error
        $genPdf = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/documents/generate', [
                'templateId' => $templateId,
                'format' => 'PDF',
            ]);

        $genPdf->assertStatus(503)
            ->assertJsonPath('data.status', 'Error');
    }

    public function test_ilovepdf_service_validates_official_server_domains_against_ssrf(): void
    {
        $service = app(ILovePdfService::class);
        $this->assertTrue($service->isValidILovePdfServer('server12.ilovepdf.com'));
        $this->assertTrue($service->isValidILovePdfServer('api.ilovepdf.com'));
        $this->assertFalse($service->isValidILovePdfServer('127.0.0.1'));
        $this->assertFalse($service->isValidILovePdfServer('evil.com/ilovepdf.com'));
        $this->assertFalse($service->isValidILovePdfServer('ilovepdf.com.attacker.net'));
    }
}
