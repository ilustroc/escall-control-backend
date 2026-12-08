<?php

namespace Tests\Feature;

use App\Models\Advisor;
use App\Models\Client;
use App\Models\ClientAccount;
use App\Models\Interaction;
use App\Models\Payment;
use App\Models\Portfolio;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\ContactCatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AcademicScenarioAndAdminUsersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(ContactCatalogSeeder::class);
    }

    private function createAdmin(): User
    {
        $role = Role::where('name', Role::ADMIN)->firstOrFail();

        return User::create([
            'name' => 'Admin Principal',
            'email' => 'admin.principal@escallperu.com',
            'password' => bcrypt('Secret123!'),
            'role_id' => $role->id,
            'active' => true,
        ]);
    }

    public function test_admin_can_manage_users_reset_password_view_activity_and_create_advisor(): void
    {
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);

        // 1. Create user with automatic authorized advisor profile
        $createRes = $this->postJson('/api/admin/users', [
            'name' => 'Asesor Operativo Nuevo',
            'email' => 'asesor.nuevo@escallperu.com',
            'password' => 'StrongPass2026!',
            'role' => 'asesor',
            'portfolio_name' => 'KP INVEST',
            'create_advisor_profile' => true,
        ]);
        $createRes->assertCreated();
        $userId = $createRes->json('data.id');
        $this->assertNotEmpty($createRes->json('data.advisorId'));

        // 2. Edit user
        $this->putJson("/api/admin/users/{$userId}", [
            'name' => 'Asesor Operativo Editado',
            'email' => 'asesor.nuevo@escallperu.com',
            'role' => 'asesor',
            'portfolio_name' => 'TEC CENTER',
        ])->assertOk()->assertJsonPath('data.name', 'Asesor Operativo Editado');

        // 3. Reset password
        $resetRes = $this->postJson("/api/admin/users/{$userId}/reset-password", []);
        $resetRes->assertOk();
        $this->assertNotEmpty($resetRes->json('data.temporaryPassword'));

        // 4. View activity
        $actRes = $this->getJson("/api/admin/users/{$userId}/activity");
        $actRes->assertOk();
        $this->assertNotEmpty($actRes->json('data.auditLogs'));

        // 5. Toggle status
        $this->patchJson("/api/admin/users/{$userId}/toggle-status")
            ->assertOk()
            ->assertJsonPath('data.active', false);

        // 6. Standalone advisor creation
        $this->postJson('/api/admin/advisors', [
            'name' => 'Asesor Independiente',
            'email' => 'indep@escallperu.com',
            'portfolio_name' => 'EXPERTIS',
        ])->assertCreated()->assertJsonPath('data.portfolioName', 'EXPERTIS');
    }

    public function test_academic_commands_create_19_users_225_dec_interactions_200_payments_idempotently_and_isolated(): void
    {
        // Real client that MUST NOT be touched by academic commands
        $realPortfolio = Portfolio::firstOrCreate(['code' => 'KP_INVEST'], ['name' => 'KP INVEST', 'active' => true]);
        $realClient = Client::create(['document_number' => '70000001', 'full_name' => 'CLIENTE REAL INTACTO']);
        ClientAccount::create([
            'client_id' => $realClient->id,
            'portfolio_id' => $realPortfolio->id,
            'account_number' => 'OP-REAL-INTACTO',
            'total_debt' => 5000.00,
        ]);

        // 1. Seed 19 academic accounts
        $this->artisan('escall:seed-academic-users')->assertExitCode(0);
        $this->assertSame(19, User::where('email', 'like', '%@academico.escallperu.com')->count());
        $this->assertSame(15, Advisor::where('code', 'like', 'ACAD-%')->count());

        // 2. Generate 225 December academic interactions (15 x 15)
        $this->artisan('escall:generate-academic-interactions', ['--per-advisor' => 15, '--seed' => 2026])
            ->assertExitCode(0);
        $this->assertSame(225, Interaction::where('source_system', 'academic_simulation')->where('is_demo', true)->count());
        $this->assertSame(0, Interaction::where('client_id', $realClient->id)->count());

        // Re-run must be idempotent (still 225)
        $this->artisan('escall:generate-academic-interactions', ['--per-advisor' => 15, '--seed' => 2026])
            ->assertExitCode(0);
        $this->assertSame(225, Interaction::where('source_system', 'academic_simulation')->count());

        // 3. Generate 200 academic payments (Sep/Oct/Nov/Dec: 50 each)
        $this->artisan('escall:generate-academic-payments', [
            '--year' => 2026,
            '--months' => '9,10,11,12',
            '--count-per-month' => 50,
            '--seed' => 2026,
        ])->assertExitCode(0);
        $this->assertSame(200, Payment::where('source_system', 'academic_simulation')->where('is_demo', true)->count());
        $this->assertSame(0, Payment::where('client_id', $realClient->id)->count());

        // Re-run must be idempotent (still 200)
        $this->artisan('escall:generate-academic-payments', [
            '--year' => 2026,
            '--months' => '9,10,11,12',
            '--count-per-month' => 50,
            '--seed' => 2026,
        ])->assertExitCode(0);
        $this->assertSame(200, Payment::where('source_system', 'academic_simulation')->count());

        // 4. Academic advisor CANNOT register interaction on real unassigned client (HTTP 403)
        config()->set('escall.allow_manual_interactions', true);
        $acadAdvisorUser = User::where('email', 'acad.kp.01@academico.escallperu.com')->firstOrFail();
        Sanctum::actingAs($acadAdvisorUser);

        $this->postJson('/api/interactions', [
            'client_id' => $realClient->id,
            'portfolio_id' => $realPortfolio->id,
            'channel' => 'call',
            'typification_code' => 'VLL',
            'observation' => 'Intento no autorizado sobre cliente real.',
        ])->assertForbidden();
    }

    public function test_advisor_performance_reports_unattributed_interactions_separately(): void
    {
        Sanctum::actingAs($this->createAdmin());

        $portfolio = Portfolio::firstOrCreate(['code' => 'KP_INVEST'], ['name' => 'KP INVEST', 'active' => true]);
        $client = Client::create(['document_number' => '80000001', 'full_name' => 'TITULAR SIN ASESOR']);
        $crId = DB::table('contact_results')->value('id');

        Interaction::create([
            'source_fingerprint' => sha1('unattr-test-1'),
            'managed_at' => '2026-12-05 10:00:00',
            'client_id' => $client->id,
            'portfolio_id' => $portfolio->id,
            'advisor_id' => null,
            'contact_result_id' => $crId,
            'document_number' => '80000001',
            'is_valid' => true,
            'is_demo' => false,
        ]);

        // Need at least 1 active advisor so controller returns full structure
        Advisor::create([
            'code' => 'ADV-ACTIVE-1',
            'name' => 'ASESOR ACTIVO',
            'normalized_name' => 'ASESOR ACTIVO',
            'email' => 'activo@escallperu.com',
            'active' => true,
        ]);

        $res = $this->getJson('/api/advisors/performance');
        $res->assertOk();
        $this->assertSame(1, $res->json('unattributed.totalInteractions'));
    }
}
