<?php

namespace Tests\Feature;

use App\Models\IntegrationAuditLog;
use App\Models\Role;
use App\Models\User;
use App\Services\ILovePdfService;
use App\Services\IntegrationConfigService;
use Database\Seeders\AdvisorAndUserSeeder;
use Database\Seeders\IhmUniversitySeeder;
use Database\Seeders\PortfolioSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminIntegrationsTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected string $adminPassword = 'AdminSecret2026!';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([
            RoleSeeder::class,
            AdvisorAndUserSeeder::class,
            PortfolioSeeder::class,
            IhmUniversitySeeder::class,
        ]);

        $adminRole = Role::where('name', Role::ADMIN)->firstOrFail();
        $this->admin = User::create([
            'name' => 'Admin Integraciones',
            'email' => 'admin.int@escall.test',
            'password' => Hash::make($this->adminPassword),
            'role_id' => $adminRole->id,
            'active' => true,
        ]);

        // Asegurar entorno limpio sin credenciales heredadas de .env durante las pruebas
        config([
            'services.ilovepdf.public_key' => null,
            'services.ilovepdf.secret_key' => null,
            'services.ilovepdf.locked_by_server' => false,
            'services.brevo.api_key' => null,
            'services.brevo.locked_by_server' => false,
        ]);
    }

    public function test_admin_can_list_and_show_integrations(): void
    {
        $res = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/integrations');

        $res->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonFragment(['provider' => 'ilovepdf'])
            ->assertJsonFragment(['provider' => 'brevo'])
            ->assertJsonFragment(['provider' => 'alerts']);

        $show = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/integrations/ilovepdf');

        $show->assertOk()
            ->assertJsonPath('data.provider', 'ilovepdf')
            ->assertJsonPath('data.isConfigured', false)
            ->assertJsonPath('data.status', 'Sin configurar');
    }

    public function test_non_admin_and_inactive_admin_are_forbidden(): void
    {
        foreach ([Role::ADVISOR, Role::SUPERVISOR, Role::ANALYST] as $roleName) {
            $role = Role::where('name', $roleName)->firstOrFail();
            $user = User::create([
                'name' => "Usuario {$roleName}",
                'email' => strtolower($roleName).'.int@escall.test',
                'password' => Hash::make('Secret2026!'),
                'role_id' => $role->id,
                'active' => true,
            ]);

            $this->actingAs($user, 'sanctum')
                ->getJson('/api/admin/integrations')
                ->assertStatus(403);

            $this->actingAs($user, 'sanctum')
                ->putJson('/api/admin/integrations/ilovepdf', [
                    'public_key' => 'pk_test',
                    'current_password' => 'Secret2026!',
                ])
                ->assertStatus(403);
        }

        // Administrador inactivo tampoco puede gestionar integraciones
        $this->admin->update(['active' => false]);
        $this->actingAs($this->admin->fresh(), 'sanctum')
            ->getJson('/api/admin/integrations')
            ->assertStatus(403);
    }

    public function test_credentials_are_encrypted_in_database_and_never_exposed_in_responses(): void
    {
        $plainPublic = 'project_public_synthetic_1234567890';
        $plainSecret = 'secret_key_synthetic_abcdef123456';

        $res = $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/admin/integrations/ilovepdf', [
                'public_key' => $plainPublic,
                'secret_key' => $plainSecret,
                'enabled' => true,
                'current_password' => $this->adminPassword,
            ]);

        $res->assertOk()
            ->assertJsonPath('data.isConfigured', true)
            ->assertJsonPath('data.statusCode', 'configured')
            ->assertJsonPath('data.configuredFields', ['public_key', 'secret_key']);

        // Verificar que ningún secreto aparezca en la respuesta JSON
        $body = $res->getContent();
        $this->assertStringNotContainsString($plainPublic, $body);
        $this->assertStringNotContainsString($plainSecret, $body);

        // Verificar almacenamiento cifrado real en MySQL/SQLite (valor crudo != texto plano)
        $rawRows = DB::table('integration_credentials')->get();
        $this->assertCount(2, $rawRows);
        foreach ($rawRows as $row) {
            $this->assertNotEquals($plainPublic, $row->encrypted_value);
            $this->assertNotEquals($plainSecret, $row->encrypted_value);
            $this->assertStringNotContainsString($plainPublic, $row->encrypted_value);
            $this->assertStringNotContainsString($plainSecret, $row->encrypted_value);
        }

        // Verificar resolución descifrada interna exclusiva en backend
        $svc = app(IntegrationConfigService::class);
        $this->assertSame($plainPublic, $svc->resolveCredential('ilovepdf', 'public_key'));
        $this->assertSame($plainSecret, $svc->resolveCredential('ilovepdf', 'secret_key'));
    }

    public function test_blank_credential_fields_preserve_existing_secrets(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/admin/integrations/ilovepdf', [
                'public_key' => 'pk_original_111',
                'secret_key' => 'sk_original_222',
                'enabled' => true,
                'current_password' => $this->adminPassword,
            ])->assertOk();

        // Actualizar enviando campos vacíos: debe conservar ambos secretos
        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/admin/integrations/ilovepdf', [
                'public_key' => '',
                'secret_key' => '',
                'enabled' => true,
                'current_password' => $this->adminPassword,
            ])->assertOk();

        $svc = app(IntegrationConfigService::class);
        $this->assertSame('pk_original_111', $svc->resolveCredential('ilovepdf', 'public_key'));
        $this->assertSame('sk_original_222', $svc->resolveCredential('ilovepdf', 'secret_key'));

        // Reemplazar solo public_key preserva secret_key
        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/admin/integrations/ilovepdf', [
                'public_key' => 'pk_replaced_333',
                'secret_key' => '',
                'enabled' => true,
                'current_password' => $this->adminPassword,
            ])->assertOk();

        $this->assertSame('pk_replaced_333', $svc->resolveCredential('ilovepdf', 'public_key'));
        $this->assertSame('sk_original_222', $svc->resolveCredential('ilovepdf', 'secret_key'));
    }

    public function test_wrong_or_missing_password_is_rejected_on_update_and_delete(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/admin/integrations/ilovepdf', [
                'public_key' => 'pk_test',
                'secret_key' => 'sk_test',
                'current_password' => 'WrongPassword!',
            ])->assertStatus(422);

        $this->actingAs($this->admin, 'sanctum')
            ->deleteJson('/api/admin/integrations/ilovepdf/credentials', [
                'current_password' => 'WrongPassword!',
            ])->assertStatus(422);
    }

    public function test_delete_credentials_removes_secrets_and_audits(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/admin/integrations/brevo', [
                'api_key' => 'xkeysib-synthetic-test-key',
                'sender_name' => 'ESCALL Control',
                'sender_email' => 'notificaciones@escall.test',
                'enabled' => true,
                'current_password' => $this->adminPassword,
            ])->assertOk();

        $del = $this->actingAs($this->admin, 'sanctum')
            ->deleteJson('/api/admin/integrations/brevo/credentials', [
                'current_password' => $this->adminPassword,
            ]);

        $del->assertOk()
            ->assertJsonPath('data.isConfigured', false)
            ->assertJsonPath('data.statusCode', 'unconfigured');

        $this->assertSame(0, DB::table('integration_credentials')->count());
        $this->assertDatabaseHas('integration_audit_logs', [
            'action' => 'delete_credentials',
            'result' => 'success',
            'user_id' => $this->admin->id,
        ]);
    }

    public function test_server_locked_integration_blocks_panel_changes_and_uses_server_config(): void
    {
        config([
            'services.ilovepdf.locked_by_server' => true,
            'services.ilovepdf.public_key' => 'pk_from_server_env',
            'services.ilovepdf.secret_key' => 'sk_from_server_env',
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/admin/integrations/ilovepdf', [
                'public_key' => 'pk_panel_attempt',
                'current_password' => $this->adminPassword,
            ])->assertStatus(403);

        $this->actingAs($this->admin, 'sanctum')
            ->patchJson('/api/admin/integrations/ilovepdf/status', ['enabled' => false])
            ->assertStatus(403);

        $this->actingAs($this->admin, 'sanctum')
            ->deleteJson('/api/admin/integrations/ilovepdf/credentials', [
                'current_password' => $this->adminPassword,
            ])->assertStatus(403);

        $svc = app(IntegrationConfigService::class);
        $this->assertSame('pk_from_server_env', $svc->resolveCredential('ilovepdf', 'public_key'));
    }

    public function test_hybrid_resolution_order_db_overrides_env_fallback_when_unlocked(): void
    {
        config([
            'services.brevo.locked_by_server' => false,
            'services.brevo.api_key' => 'env_fallback_key',
        ]);

        $svc = app(IntegrationConfigService::class);
        // Sin credencial en BD -> usa .env fallback
        $this->assertSame('env_fallback_key', $svc->resolveCredential('brevo', 'api_key'));

        // Al guardar credencial cifrada en BD -> prevalece sobre .env fallback
        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/admin/integrations/brevo', [
                'api_key' => 'db_encrypted_key_priority',
                'enabled' => true,
                'current_password' => $this->adminPassword,
            ])->assertOk();

        $this->assertSame('db_encrypted_key_priority', $svc->resolveCredential('brevo', 'api_key'));
    }

    public function test_enable_disable_toggle_and_audit_trail_contain_no_secrets(): void
    {
        $secret = 'xkeysib-never-log-this-secret';
        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/admin/integrations/brevo', [
                'api_key' => $secret,
                'enabled' => true,
                'current_password' => $this->adminPassword,
            ])->assertOk();

        $this->actingAs($this->admin, 'sanctum')
            ->patchJson('/api/admin/integrations/brevo/status', ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.status', 'Desactivado');

        $auditRes = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/integrations/brevo/audit');

        $auditRes->assertOk();
        $this->assertGreaterThanOrEqual(2, count($auditRes->json('data')));
        $this->assertStringNotContainsString($secret, $auditRes->getContent());

        // Verificar que la tabla de auditoría tampoco contenga el secreto
        $allLogs = IntegrationAuditLog::all()->toJson();
        $this->assertStringNotContainsString($secret, $allLogs);
    }

    public function test_ilovepdf_test_authentication_handles_success_401_and_429(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/admin/integrations/ilovepdf', [
                'public_key' => 'pk_test_auth',
                'secret_key' => 'sk_test_auth',
                'enabled' => true,
                'current_password' => $this->adminPassword,
            ])->assertOk();

        // Secuencia de respuestas: 200 -> 401 -> 429
        Http::fake([
            'api.ilovepdf.com/v1/auth' => Http::sequence()
                ->push(['token' => 'jwt_synthetic_token'], 200)
                ->push(['error' => 'unauthorized'], 401)
                ->push(['error' => 'too many requests'], 429),
        ]);

        // 1. Éxito (200)
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/integrations/ilovepdf/test')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('statusCode', 'AUTHENTICATED')
            ->assertJsonPath('integration.statusCode', 'connected');

        // 2. Credenciales inválidas (401)
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/integrations/ilovepdf/test')
            ->assertStatus(422)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('statusCode', 'INVALID_CREDENTIALS');

        // 3. Rate limit (429)
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/integrations/ilovepdf/test')
            ->assertStatus(422)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('statusCode', 'RATE_LIMITED');
    }

    public function test_ilovepdf_anti_ssrf_and_pdf_header_validation_and_full_conversion_flow(): void
    {
        $iLovePdf = app(ILovePdfService::class);
        $this->assertTrue($iLovePdf->isValidILovePdfServer('api14.ilovepdf.com'));
        $this->assertFalse($iLovePdf->isValidILovePdfServer('127.0.0.1'));
        $this->assertFalse($iLovePdf->isValidILovePdfServer('evil.example.com'));
        $this->assertFalse($iLovePdf->isValidILovePdfServer('ilovepdf.com.attacker.com'));

        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/admin/integrations/ilovepdf', [
                'public_key' => 'pk_conv_test',
                'secret_key' => 'sk_conv_test',
                'enabled' => true,
                'current_password' => $this->adminPassword,
            ])->assertOk();

        // Secuencia de 2 flujos: primero PDF válido (%PDF-1.4), segundo payload inválido
        Http::fake([
            'https://api.ilovepdf.com/v1/auth' => Http::response(['token' => 'jwt_123'], 200),
            'https://api.ilovepdf.com/v1/start/officepdf' => Http::sequence()
                ->push(['server' => 'api12.ilovepdf.com', 'task' => 'task_abc123'], 200)
                ->push(['server' => 'api12.ilovepdf.com', 'task' => 'task_badpdf'], 200),
            'https://api12.ilovepdf.com/v1/upload' => Http::response([
                'server_filename' => 'uploaded_test.docx',
            ], 200),
            'https://api12.ilovepdf.com/v1/process' => Http::response([
                'download_filename' => 'output_test.pdf',
            ], 200),
            'https://api12.ilovepdf.com/v1/download/task_abc123' => Http::response(
                "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF",
                200,
                ['Content-Type' => 'application/pdf']
            ),
            'https://api12.ilovepdf.com/v1/download/task_badpdf' => Http::response('<html>Not a PDF</html>', 200),
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/integrations/ilovepdf/convert-test')
            ->assertOk()
            ->assertJsonPath('ok', true);

        // Respuesta corrupta sin encabezado %PDF- debe fallar
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/integrations/ilovepdf/convert-test')
            ->assertStatus(422)
            ->assertJsonPath('ok', false);
    }

    public function test_brevo_test_connection_and_send_test_email_with_http_fake(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/admin/integrations/brevo', [
                'api_key' => 'xkeysib-synthetic-brevo-123',
                'sender_name' => 'ESCALL Control',
                'sender_email' => 'noreply@escall.test',
                'enabled' => true,
                'current_password' => $this->adminPassword,
            ])->assertOk();

        Http::fake([
            'https://api.brevo.com/v3/account' => Http::sequence()
                ->push(['email' => 'noreply@escall.test'], 200)
                ->push(['message' => 'Key not found'], 401),
            'https://api.brevo.com/v3/smtp/email' => Http::response(['messageId' => '<msg-test-001@brevo>'], 201),
        ]);

        // Conexión válida
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/integrations/brevo/test')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('statusCode', 'CONNECTED');

        // Envío de correo de comprobación
        $send = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/integrations/brevo/send-test', [
                'recipient_email' => 'destino@escall.test',
            ]);

        $send->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('messageId', '<msg-test-001@brevo>');

        $this->assertStringNotContainsString('xkeysib-synthetic-brevo-123', $send->getContent());

        // Credencial inválida (401)
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/integrations/brevo/test')
            ->assertStatus(422)
            ->assertJsonPath('statusCode', 'INVALID_CREDENTIALS');
    }

    public function test_alerts_configuration_and_unknown_provider_404(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/admin/integrations/alerts', [
                'enabled' => true,
                'enabled_categories' => ['promesas', 'pagos'],
                'enabled_priorities' => ['Crítica', 'Alta'],
                'channels' => ['interno', 'navegador'],
            ])
            ->assertOk()
            ->assertJsonPath('data.settings.enabled_categories', ['promesas', 'pagos']);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/integrations/alerts/test')
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/integrations/unknown_provider')
            ->assertStatus(404);
    }

    public function test_rate_limiting_protects_integration_test_endpoint(): void
    {
        Http::fake([
            'https://api.brevo.com/v3/account' => Http::response(['email' => 'ok@escall.test'], 200),
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->putJson('/api/admin/integrations/brevo', [
                'api_key' => 'xkeysib-rate-test',
                'enabled' => true,
                'current_password' => $this->adminPassword,
            ])->assertOk();

        $got429 = false;
        for ($i = 0; $i < 18; $i++) {
            $resp = $this->actingAs($this->admin, 'sanctum')
                ->postJson('/api/admin/integrations/brevo/test');
            if ($resp->status() === 429) {
                $got429 = true;
                break;
            }
        }

        $this->assertTrue($got429, 'Se esperaba HTTP 429 al superar el rate limit de pruebas de integración.');
    }
}
