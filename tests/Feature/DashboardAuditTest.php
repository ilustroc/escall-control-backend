<?php

namespace Tests\Feature;

use App\Models\Advisor;
use App\Models\Assignment;
use App\Models\AssignmentPeriod;
use App\Models\Client;
use App\Models\ClientAccount;
use App\Models\ContactResult;
use App\Models\Interaction;
use App\Models\Payment;
use App\Models\Portfolio;
use App\Models\PaymentPromise;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\ContactCatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DashboardAuditTest extends TestCase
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
            'name' => 'Admin Auditoria',
            'email' => 'admin.audit@escallperu.com',
            'password' => bcrypt('Secret123!'),
            'role_id' => $role->id,
            'active' => true,
        ]);
    }

    public function test_dashboard_kpis_use_dynamic_active_period_and_distinguish_registered_vs_assigned(): void
    {
        Sanctum::actingAs($this->createAdmin());

        $portfolio = Portfolio::firstOrCreate(
            ['code' => 'KP_INVEST'],
            ['name' => 'KP INVEST', 'status' => 'active', 'is_demo' => false]
        );
        $advisor = Advisor::create([
            'code' => 'ADV-REAL-01',
            'name' => 'ASESOR REAL UNO',
            'normalized_name' => 'ASESOR REAL UNO',
            'email' => 'asesor.real@escallperu.com',
            'active' => true,
            'is_demo' => false,
        ]);
        $period = AssignmentPeriod::create([
            'code' => '2026-04',
            'name' => 'Abril 2026',
            'start_date' => '2026-04-01',
            'end_date' => '2026-04-30',
            'is_active' => true,
        ]);

        // Historical client (registered in DB, NO assignment in latest period 2026-04)
        Client::create([
            'document_number' => '10000001',
            'full_name' => 'TITULAR HISTORICO',
            'is_demo' => false,
        ]);

        // Active client assigned in 2026-04
        $activeClient = Client::create([
            'document_number' => '10000002',
            'full_name' => 'TITULAR ACTIVO',
            'is_demo' => false,
        ]);
        $account = ClientAccount::create([
            'client_id' => $activeClient->id,
            'portfolio_id' => $portfolio->id,
            'account_number' => 'OP-REAL-001',
            'entity_name_raw' => 'BANCO REAL',
            'capital_debt' => 1000.00,
            'total_debt' => 1500.00,
            'is_demo' => false,
        ]);
        Assignment::create([
            'client_account_id' => $account->id,
            'assignment_period_id' => $period->id,
            'advisor_id' => $advisor->id,
            'assigned_at' => '2026-04-01 08:00:00',
            'status' => 'active',
        ]);

        // Demo record that MUST be excluded when include_demo is not set
        $demoPortfolio = Portfolio::firstOrCreate(
            ['code' => 'CARTERA_A'],
            ['name' => 'CARTERA DEMO A', 'status' => 'active', 'is_demo' => true]
        );
        $demoPeriod = AssignmentPeriod::create([
            'code' => '2026-04-DEMO',
            'name' => 'Abril 2026 Demo',
            'start_date' => '2026-04-01',
            'end_date' => '2026-04-30',
            'is_active' => true,
        ]);
        $demoClient = Client::create([
            'document_number' => '99999999',
            'full_name' => 'CLIENTE DEMO',
        ]);
        $demoClient->forceFill(['is_demo' => true])->save();
        $demoAccount = ClientAccount::create([
            'client_id' => $demoClient->id,
            'portfolio_id' => $demoPortfolio->id,
            'account_number' => 'OP-DEMO-001',
            'entity_name_raw' => 'DEMO',
            'capital_debt' => 99999.00,
            'total_debt' => 99999.00,
        ]);
        $demoAccount->forceFill(['is_demo' => true])->save();
        Assignment::create([
            'client_account_id' => $demoAccount->id,
            'assignment_period_id' => $demoPeriod->id,
            'assigned_at' => '2026-04-01 08:00:00',
            'status' => 'active',
        ]);

        // Seeded contact results for 3 official groups
        $crCd = ContactResult::query()
            ->join('contact_groups', 'contact_groups.id', '=', 'contact_results.contact_group_id')
            ->where('contact_groups.code', 'CD')
            ->select('contact_results.*')
            ->firstOrFail();
        $crCi = ContactResult::query()
            ->join('contact_groups', 'contact_groups.id', '=', 'contact_results.contact_group_id')
            ->where('contact_groups.code', 'CI')
            ->select('contact_results.*')
            ->firstOrFail();
        $crNc = ContactResult::query()
            ->join('contact_groups', 'contact_groups.id', '=', 'contact_results.contact_group_id')
            ->where('contact_groups.code', 'NC')
            ->select('contact_results.*')
            ->firstOrFail();

        $int1 = Interaction::create([
            'source_fingerprint' => sha1('audit-int-1'),
            'client_id' => $activeClient->id,
            'client_account_id' => $account->id,
            'portfolio_id' => $portfolio->id,
            'advisor_id' => $advisor->id,
            'contact_result_id' => $crCd->id,
            'document_number' => $activeClient->document_number,
            'contact_type_raw' => 'CONTACTO EFECTIVO',
            'result_type_raw' => 'PROMESA DE PAGO',
            'managed_at' => '2026-04-05 10:00:00',
            'is_valid' => true,
            'is_demo' => false,
        ]);
        Interaction::create([
            'source_fingerprint' => sha1('audit-int-2'),
            'client_id' => $activeClient->id,
            'client_account_id' => $account->id,
            'portfolio_id' => $portfolio->id,
            'advisor_id' => $advisor->id,
            'contact_result_id' => $crCi->id,
            'document_number' => $activeClient->document_number,
            'contact_type_raw' => 'CONTACTO NO EFECTIVO',
            'result_type_raw' => 'MENSAJE CON TERCERO',
            'managed_at' => '2026-04-06 11:00:00',
            'is_valid' => true,
            'is_demo' => false,
        ]);
        Interaction::create([
            'source_fingerprint' => sha1('audit-int-3'),
            'client_id' => $activeClient->id,
            'client_account_id' => $account->id,
            'portfolio_id' => $portfolio->id,
            'advisor_id' => $advisor->id,
            'contact_result_id' => $crNc->id,
            'document_number' => $activeClient->document_number,
            'contact_type_raw' => 'NO CONTACTO',
            'result_type_raw' => 'NO CONTESTA',
            'managed_at' => '2026-04-06 12:00:00',
            'is_valid' => true,
            'is_demo' => false,
        ]);

        PaymentPromise::create([
            'interaction_id' => $int1->id,
            'client_id' => $activeClient->id,
            'client_account_id' => $account->id,
            'portfolio_id' => $portfolio->id,
            'advisor_id' => $advisor->id,
            'promise_date' => '2026-04-15',
            'amount' => 500.00,
            'status' => 'pendiente',
            'is_demo' => false,
        ]);

        Payment::create([
            'client_id' => $activeClient->id,
            'client_account_id' => $account->id,
            'portfolio_id' => $portfolio->id,
            'advisor_id' => $advisor->id,
            'payment_date' => '2026-04-10',
            'amount' => 250.00,
            'channel' => 'BCP',
            'reconciled' => true,
            'is_demo' => false,
        ]);

        $response = $this->getJson('/api/dashboard/kpis');
        $response->assertOk();

        $json = $response->json('data');
        $this->assertSame('2026-04', $json['selectedPeriod']);
        $this->assertFalse((bool) ($json['periodNotFound'] ?? false));
        $this->assertSame(2, $json['totalRegisteredClients']); // 2 real clients (demo excluded)
        $this->assertSame(1, $json['totalAssignedCustomers']); // only 1 assigned in 2026-04
        $this->assertSame(1, $json['totalAssignedAccounts']);
        $this->assertSame(1, $json['managedCustomers']);
        $this->assertEquals(100.0, $json['coveragePercent']); // historical client does NOT dilute coverage
        $this->assertSame(3, $json['totalInteractions']);
        $this->assertSame(1, $json['effectiveContactCount']);
        $this->assertSame(1, $json['nonEffectiveContactCount']);
        $this->assertSame(1, $json['noContactCount']);
        $this->assertSame(1, $json['pdpCount']);
        $this->assertEquals(500.0, $json['pdpTotalAmount']);
        $this->assertSame(1, $json['paymentsCount']);
        $this->assertEquals(250.0, $json['totalPaidAmount']);
        $this->assertEquals(1500.0, $json['totalDebtAssigned']); // demo 99999 excluded

        $portfolioNames = array_column($json['portfolioComparison'], 'name');
        $this->assertContains('KP INVEST', $portfolioNames);
        $this->assertNotContains('CARTERA DEMO A', $portfolioNames);
    }

    public function test_non_existent_period_returns_zero_instead_of_broadening(): void
    {
        Sanctum::actingAs($this->createAdmin());

        $portfolio = Portfolio::firstOrCreate(
            ['code' => 'KP_INVEST'],
            ['name' => 'KP INVEST', 'status' => 'active', 'is_demo' => false]
        );
        $period = AssignmentPeriod::create([
            'code' => '2026-04',
            'name' => 'Abril 2026',
            'start_date' => '2026-04-01',
            'end_date' => '2026-04-30',
            'is_active' => true,
        ]);
        $client = Client::create([
            'document_number' => '20000001',
            'full_name' => 'TITULAR EXISTENTE',
            'is_demo' => false,
        ]);
        $account = ClientAccount::create([
            'client_id' => $client->id,
            'portfolio_id' => $portfolio->id,
            'account_number' => 'OP-EXIST-001',
            'entity_name_raw' => 'BANCO',
            'total_debt' => 800.00,
            'is_demo' => false,
        ]);
        Assignment::create([
            'client_account_id' => $account->id,
            'assignment_period_id' => $period->id,
            'assigned_at' => '2026-04-01 08:00:00',
            'status' => 'active',
        ]);

        $response = $this->getJson('/api/dashboard/kpis?period=2025-01');
        $response->assertOk();

        $json = $response->json('data');
        $this->assertSame('2025-01', $json['selectedPeriod']);
        $this->assertTrue((bool) $json['periodNotFound']);
        $this->assertSame(0, $json['totalAssignedCustomers']);
        $this->assertSame(0, $json['totalAssignedAccounts']);
        $this->assertSame(0, $json['totalInteractions']);
        $this->assertEquals(0.0, $json['totalDebtAssigned']);
        $this->assertSame([], $json['portfolioComparison']);
    }

    public function test_advisor_cannot_override_advisor_id_on_dashboard(): void
    {
        $portfolio = Portfolio::firstOrCreate(
            ['code' => 'KP_INVEST'],
            ['name' => 'KP INVEST', 'status' => 'active', 'is_demo' => false]
        );
        $period = AssignmentPeriod::create([
            'code' => '2026-04',
            'name' => 'Abril 2026',
            'start_date' => '2026-04-01',
            'end_date' => '2026-04-30',
            'is_active' => true,
        ]);
        $adv1 = Advisor::create(['code' => 'ADV-01', 'name' => 'ASESOR UNO', 'normalized_name' => 'ASESOR UNO', 'email' => 'adv1@escallperu.com', 'active' => true, 'is_demo' => false]);
        $adv2 = Advisor::create(['code' => 'ADV-02', 'name' => 'ASESOR DOS', 'normalized_name' => 'ASESOR DOS', 'email' => 'adv2@escallperu.com', 'active' => true, 'is_demo' => false]);

        $c1 = Client::create(['document_number' => '30000001', 'full_name' => 'CLIENTE A1', 'is_demo' => false]);
        $c2 = Client::create(['document_number' => '30000002', 'full_name' => 'CLIENTE A2', 'is_demo' => false]);

        $a1 = ClientAccount::create(['client_id' => $c1->id, 'portfolio_id' => $portfolio->id, 'account_number' => 'OP-A1', 'total_debt' => 100.00, 'is_demo' => false]);
        $a2 = ClientAccount::create(['client_id' => $c2->id, 'portfolio_id' => $portfolio->id, 'account_number' => 'OP-A2', 'total_debt' => 900.00, 'is_demo' => false]);

        Assignment::create(['client_account_id' => $a1->id, 'assignment_period_id' => $period->id, 'advisor_id' => $adv1->id, 'assigned_at' => '2026-04-01 08:00:00', 'status' => 'active']);
        Assignment::create(['client_account_id' => $a2->id, 'assignment_period_id' => $period->id, 'advisor_id' => $adv2->id, 'assigned_at' => '2026-04-01 08:00:00', 'status' => 'active']);

        $advisorRole = Role::where('name', Role::ADVISOR)->firstOrFail();
        $advisorUser = User::create([
            'name' => 'Asesor Uno',
            'email' => 'asesor1.audit@escallperu.com',
            'password' => bcrypt('Secret123!'),
            'role_id' => $advisorRole->id,
            'active' => true,
            'advisor_id' => $adv1->id,
        ]);
        Sanctum::actingAs($advisorUser);

        // Attempt to query adv2's data
        $response = $this->getJson('/api/dashboard/kpis?advisor_id=' . $adv2->id);
        $response->assertOk();
        $this->assertSame(1, $response->json('data.totalAssignedCustomers'));
        $this->assertEquals(100.0, $response->json('data.totalDebtAssigned'));
    }
}
