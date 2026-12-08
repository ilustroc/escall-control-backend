<?php

namespace Tests\Feature;

use App\Models\Advisor;
use App\Models\Assignment;
use App\Models\AssignmentPeriod;
use App\Models\Client;
use App\Models\ClientAccount;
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

class OperationalCommandsAndModulesTest extends TestCase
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
            'name' => 'Admin Operativo',
            'email' => 'admin.ops@escallperu.com',
            'password' => bcrypt('Secret123!'),
            'role_id' => $role->id,
            'active' => true,
        ]);
    }

    public function test_simulated_payments_and_advisor_interactions_commands_are_idempotent_and_populate_modules(): void
    {
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);

        $portfolio = Portfolio::firstOrCreate(
            ['code' => 'KP_INVEST'],
            ['name' => 'KP INVEST', 'status' => 'active', 'is_demo' => false]
        );
        $period = AssignmentPeriod::create([
            'code' => '2026-12',
            'name' => 'Diciembre 2026',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
        ]);

        $adv1 = Advisor::create(['code' => 'ADV-T1', 'name' => 'ROSA MELGAREJO', 'normalized_name' => 'ROSA MELGAREJO', 'email' => 'rosa@escallperu.com', 'active' => true, 'is_demo' => false]);
        $adv2 = Advisor::create(['code' => 'ADV-T2', 'name' => 'CARLOS QUISPE', 'normalized_name' => 'CARLOS QUISPE', 'email' => 'carlos@escallperu.com', 'active' => true, 'is_demo' => false]);

        for ($i = 1; $i <= 10; $i++) {
            $client = Client::create([
                'document_number' => '450000' . str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                'full_name' => "TITULAR REAL {$i}",
                'is_demo' => false,
            ]);
            $acc = ClientAccount::create([
                'client_id' => $client->id,
                'portfolio_id' => $portfolio->id,
                'account_number' => "OP-KP-{$i}",
                'entity_name_raw' => 'KP INVEST',
                'capital_debt' => 900.00,
                'total_debt' => 1200.00,
                'is_demo' => false,
            ]);
            Assignment::create([
                'client_account_id' => $acc->id,
                'assignment_period_id' => $period->id,
                'advisor_id' => $i % 2 === 0 ? $adv1->id : $adv2->id,
                'assigned_at' => '2026-12-01 09:00:00',
                'status' => 'active',
            ]);
        }

        // 1. Generar gestiones trazables sobre asesores reales
        $this->artisan('escall:generate-advisor-interactions', [
            '--year' => 2026,
            '--months' => '9,10,11,12',
            '--per-advisor-per-month' => 4,
            '--seed' => 2026,
        ])->assertExitCode(0);

        $intCountFirst = DB::table('interactions')->where('source_system', 'simulation')->count();
        $this->assertSame(32, $intCountFirst); // 2 advisors * 4 months * 4

        // Re-run must be idempotent (0 duplicates)
        $this->artisan('escall:generate-advisor-interactions', [
            '--year' => 2026,
            '--months' => '9,10,11,12',
            '--per-advisor-per-month' => 4,
            '--seed' => 2026,
        ])->assertExitCode(0);
        $this->assertSame(32, DB::table('interactions')->where('source_system', 'simulation')->count());

        // 2. Generar pagos simulados (dry-run primero)
        $this->artisan('escall:generate-simulated-payments', [
            '--year' => 2026,
            '--months' => '9,10,11,12',
            '--count-per-month' => 5,
            '--seed' => 2026,
            '--dry-run' => true,
        ])->assertExitCode(0);
        $this->assertSame(0, Payment::where('source_system', 'simulation')->count());

        // Ejecución real
        $this->artisan('escall:generate-simulated-payments', [
            '--year' => 2026,
            '--months' => '9,10,11,12',
            '--count-per-month' => 5,
            '--seed' => 2026,
        ])->assertExitCode(0);
        $this->assertSame(20, Payment::where('source_system', 'simulation')->where('is_demo', false)->count());

        // Re-run idempotente
        $this->artisan('escall:generate-simulated-payments', [
            '--year' => 2026,
            '--months' => '9,10,11,12',
            '--count-per-month' => 5,
            '--seed' => 2026,
        ])->assertExitCode(0);
        $this->assertSame(20, Payment::where('source_system', 'simulation')->count());

        // 3. Rendimiento de asesores debe poblarse con los 2 asesores y métricas reales
        $perfRes = $this->getJson('/api/advisors/performance');
        $perfRes->assertOk();
        $this->assertCount(2, $perfRes->json('data'));
        $this->assertGreaterThan(0, $perfRes->json('data.0.totalInteractions'));
        $this->assertGreaterThan(0, $perfRes->json('data.0.collectedAmount'));

        // 4. Evaluar alertas operativas por comando y por endpoint
        $this->artisan('escall:generate-operational-alerts')->assertExitCode(0);
        $evalRes = $this->postJson('/api/alerts/evaluate');
        $evalRes->assertOk();
        $this->assertGreaterThan(0, $evalRes->json('data.evaluatedTypes'));

        $alertsRes = $this->getJson('/api/alerts');
        $alertsRes->assertOk();
        $this->assertNotEmpty($alertsRes->json('data'));
    }

    public function test_control_center_sync_endpoints_expose_production_etl_runs(): void
    {
        Sanctum::actingAs($this->createAdmin());

        DB::table('production_import_runs')->insert([
            'scope' => 'all',
            'is_dry_run' => false,
            'status' => 'completed',
            'source_database' => 'escarperu_production',
            'target_database' => 'escarperu_control',
            'batch_size' => 1000,
            'read_count' => 142822,
            'inserted_count' => 120677,
            'updated_count' => 3338,
            'skipped_count' => 0,
            'rejected_count' => 22145,
            'duration_ms' => 45200,
            'started_at' => '2026-12-07 10:00:00',
            'finished_at' => '2026-12-07 10:00:45',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $statusRes = $this->getJson('/api/sync/status');
        $statusRes->assertOk();
        $this->assertTrue($statusRes->json('data.crmConnected'));
        $this->assertSame(1, $statusRes->json('data.totalRuns'));
        $this->assertSame(142822, $statusRes->json('data.summary.processedCount'));
        $this->assertSame(120677, $statusRes->json('data.summary.insertedCount'));

        $runsRes = $this->getJson('/api/sync/runs');
        $runsRes->assertOk();
        $this->assertGreaterThanOrEqual(1, count($runsRes->json('data')));
        $this->assertStringStartsWith('ETL-', $runsRes->json('data.0.id'));
        $this->assertSame(142822, $runsRes->json('data.0.processedCount'));
    }
}
