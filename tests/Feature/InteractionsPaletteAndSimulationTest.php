<?php

namespace Tests\Feature;

use App\Console\Commands\GenerateDemoPaymentsCommand;
use App\Models\Advisor;
use App\Models\Assignment;
use App\Models\AssignmentPeriod;
use App\Models\Client;
use App\Models\ClientAccount;
use App\Models\Interaction;
use App\Models\Portfolio;
use App\Models\Role;
use App\Models\User;
use App\Support\OfficialTypificationCatalog;
use Database\Seeders\ContactCatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class InteractionsPaletteAndSimulationTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $advisorUser;

    protected Advisor $advisor;

    protected Portfolio $portfolio;

    protected Client $client;

    protected ClientAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RoleSeeder::class, ContactCatalogSeeder::class]);

        $adminRole = Role::where('name', Role::ADMIN)->firstOrFail();
        $advisorRole = Role::where('name', Role::ADVISOR)->firstOrFail();

        $this->advisor = Advisor::create([
            'code' => 'ADV-REAL-01',
            'name' => 'Asesor Real Uno',
            'normalized_name' => 'ASESOR REAL UNO',
            'email' => 'asesor.real@escallperu.com',
            'active' => true,
        ]);

        $this->admin = User::create([
            'name' => 'Admin Real',
            'email' => 'admin.real@escallperu.com',
            'password' => Hash::make('StrongProd2026!'),
            'role_id' => $adminRole->id,
            'active' => true,
        ]);

        $this->advisorUser = User::create([
            'name' => 'Asesor Real Uno',
            'email' => 'asesor.real@escallperu.com',
            'password' => Hash::make('StrongProd2026!'),
            'role_id' => $advisorRole->id,
            'advisor_id' => $this->advisor->id,
            'active' => true,
        ]);

        $this->portfolio = Portfolio::create([
            'code' => 'EXPERTIS',
            'name' => 'EXPERTIS',
            'active' => true,
        ]);

        $this->client = Client::create([
            'document_type' => 'DNI',
            'document_number' => '00778899',
            'full_name' => 'TITULAR REAL PRUEBA',
            'phone' => '999000111',
            'is_demo' => false,
        ]);

        $this->account = ClientAccount::create([
            'client_id' => $this->client->id,
            'portfolio_id' => $this->portfolio->id,
            'account_number' => 'OP-REAL-001',
            'capital_amount' => 1200.00,
            'total_debt' => 1500.00,
            'status' => 'activa',
            'is_demo' => false,
        ]);
    }

    public function test_official_17_codes_weights_and_shared_can_ppc_description_work(): void
    {
        $codeToId = OfficialTypificationCatalog::syncToDatabase();
        $this->assertCount(17, $codeToId);

        $can = DB::table('contact_results')->where('code', 'CAN')->first();
        $ppc = DB::table('contact_results')->where('code', 'PPC')->first();
        $noc = DB::table('contact_results')->where('code', 'NOC')->first();

        $this->assertSame('CANCELACION TOTAL', $can->name);
        $this->assertSame('CANCELACION TOTAL', $ppc->name);
        $this->assertSame(1, (int) $can->weight);
        $this->assertSame(2, (int) $ppc->weight);
        $this->assertSame(17, (int) $noc->weight);
        $this->assertSame('CONTACTO EFECTIVO', $can->official_contact_type);
        $this->assertSame('NO CONTACTO', $noc->official_contact_type);

        $res = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/catalogs/tipificaciones?official=1');

        $res->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.name', 'CONTACTO EFECTIVO')
            ->assertJsonPath('data.0.color', 'green')
            ->assertJsonPath('data.1.name', 'CONTACTO NO EFECTIVO')
            ->assertJsonPath('data.1.color', 'orange')
            ->assertJsonPath('data.2.name', 'NO CONTACTO')
            ->assertJsonPath('data.2.color', 'red');
    }

    public function test_manual_interaction_respects_feature_flag_validates_relations_and_is_idempotent(): void
    {
        // 1. Con flag desactivado (default) devuelve 403
        config(['escall.allow_manual_interactions' => false]);
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/interactions', [
                'client_id' => $this->client->id,
                'portfolio_id' => $this->portfolio->id,
                'channel' => 'call',
                'typification_code' => 'PPM',
                'observation' => 'Intento bloqueado por flag',
            ])->assertStatus(403);

        // 2. Habilitando flag: crea gestión con peso/contacto automático, created_by_user_id y advisor_id=null para admin
        config(['escall.allow_manual_interactions' => true]);
        $payload = [
            'client_id' => $this->client->id,
            'portfolio_id' => $this->portfolio->id,
            'client_account_id' => $this->account->id,
            'phone' => '999000111',
            'channel' => 'call',
            'typification_code' => 'PPM',
            'observation' => 'Acuerdo en 3 cuotas confirmado con titular',
            'has_commitment' => true,
            'commitment_date' => '2026-12-15',
            'commitment_amount' => 450.00,
            'idempotency_key' => 'manual-key-001',
        ];

        $create = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/interactions', $payload);

        $create->assertStatus(201)
            ->assertJsonPath('data.typificationCode', 'PPM')
            ->assertJsonPath('data.contactType', 'CONTACTO EFECTIVO')
            ->assertJsonPath('data.weight', 3)
            ->assertJsonPath('data.advisorId', null)
            ->assertJsonPath('data.createdByUserId', (string) $this->admin->id)
            ->assertJsonPath('data.accountNumber', 'OP-REAL-001')
            ->assertJsonPath('data.isDemo', false);

        // 3. Idempotencia: misma idempotency_key no duplica gestión ni promesa
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/interactions', $payload)
            ->assertOk();

        $this->assertSame(1, DB::table('interactions')->count());
        $this->assertSame(1, DB::table('payment_promises')->count());
        $this->assertSame(0, DB::table('payments')->count());

        // 4. Cuenta que no pertenece a la cartera indicada -> 422
        $otherPortfolio = Portfolio::firstOrCreate(['code' => 'KP_INVEST'], ['name' => 'KP INVEST', 'active' => true]);
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/interactions', [
                'client_id' => $this->client->id,
                'portfolio_id' => $otherPortfolio->id,
                'client_account_id' => $this->account->id,
                'channel' => 'call',
                'typification_code' => 'VLL',
                'observation' => 'Cartera incorrecta para esta cuenta',
            ])->assertStatus(422);
    }

    public function test_advisor_cannot_log_interaction_for_unassigned_client_but_can_for_assigned(): void
    {
        config(['escall.allow_manual_interactions' => true]);

        // Sin asignación -> 403
        $this->actingAs($this->advisorUser, 'sanctum')
            ->postJson('/api/interactions', [
                'client_id' => $this->client->id,
                'portfolio_id' => $this->portfolio->id,
                'channel' => 'call',
                'typification_code' => 'VLL',
                'observation' => 'Intento sin asignación',
            ])->assertStatus(403);

        // Con asignación válida -> 201
        $period = AssignmentPeriod::create([
            'code' => '202612',
            'name' => 'Diciembre 2026',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
        ]);
        Assignment::create([
            'client_account_id' => $this->account->id,
            'assignment_period_id' => $period->id,
            'advisor_id' => $this->advisor->id,
            'assigned_at' => '2026-12-01 00:00:00',
            'status' => 'vigente',
        ]);

        $this->actingAs($this->advisorUser, 'sanctum')
            ->postJson('/api/interactions', [
                'client_id' => $this->client->id,
                'portfolio_id' => $this->portfolio->id,
                'channel' => 'whatsapp',
                'typification_code' => 'VLL',
                'observation' => 'Cliente asignado solicita llamada mañana',
            ])->assertStatus(201)
            ->assertJsonPath('data.advisorId', (string) $this->advisor->id);
    }

    public function test_server_side_pagination_filters_csv_export_and_homologation_command(): void
    {
        // Insertar gestión con tipificación heredada 'NO CONTESTA' y otra 'PROMESA DE PAGO' con fecha/monto
        Interaction::create([
            'source_fingerprint' => hash('sha256', 'legacy-1'),
            'managed_at' => '2026-12-07 10:00:00',
            'client_id' => $this->client->id,
            'portfolio_id' => $this->portfolio->id,
            'contact_result_id' => 15,
            'document_number' => '00778899',
            'phone' => '999000111',
            'channel' => 'call',
            'observation' => 'No contestó llamada',
            'result_type_raw' => 'NO CONTESTA',
            'source_system' => 'escarperu_production.gestiones_sp',
            'is_demo' => false,
        ]);

        Interaction::create([
            'source_fingerprint' => hash('sha256', 'legacy-2'),
            'managed_at' => '2026-12-07 11:00:00',
            'client_id' => $this->client->id,
            'portfolio_id' => $this->portfolio->id,
            'contact_result_id' => 4,
            'document_number' => '00778899',
            'phone' => '999000111',
            'channel' => 'call',
            'observation' => 'Promesa confirmada',
            'result_type_raw' => 'PROMESA DE PAGO',
            'commitment_date_raw' => '2026-12-18',
            'commitment_amount_raw' => 300.00,
            'source_system' => 'escarperu_production.gestiones_sp',
            'is_demo' => false,
        ]);

        // Dry-run no escribe
        $this->artisan('escall:homologate-interactions', ['--dry-run' => true])->assertExitCode(0);
        $this->assertSame(0, DB::table('payment_promises')->count());

        // Ejecución real homologa a NOC y TAT y crea promesa respaldada (sin crear pagos efectivos)
        $this->artisan('escall:homologate-interactions', ['--batch' => 100])->assertExitCode(0);
        $this->assertSame(1, DB::table('payment_promises')->count());
        $this->assertSame(0, DB::table('payments')->count());

        // Paginación server-side y filtro por typification_code=NOC
        $list = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/interactions?per_page=15&typification_code=NOC');

        $list->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.typificationCode', 'NOC')
            ->assertJsonPath('data.0.contactType', 'NO CONTACTO')
            ->assertJsonPath('data.0.weight', 17)
            ->assertJsonPath('data.0.advisorName', 'Sin asesor identificado')
            ->assertJsonPath('data.0.accountNumber', 'OP-REAL-001');

        // Exportación CSV streaming
        $csv = $this->actingAs($this->admin, 'sanctum')
            ->get('/api/interactions/export?typification_code=NOC');
        $csv->assertOk();
        $this->assertStringContainsString('00778899', $csv->streamedContent());
        $this->assertStringContainsString('NOC', $csv->streamedContent());
    }

    public function test_demo_payments_simulator_is_reproducible_isolated_and_blocks_production_dbs(): void
    {
        // Dry-run no inserta pagos
        $this->artisan('escall:generate-demo-payments', [
            '--year' => 2026,
            '--count' => 25,
            '--seed' => 2026,
            '--dry-run' => true,
        ])->assertExitCode(0);
        $this->assertSame(0, DB::table('payments')->count());

        // Ejecución real en entorno de pruebas: genera 25 pagos SIM-2026-* con is_demo=true y source_system=simulation
        $this->artisan('escall:generate-demo-payments', [
            '--year' => 2026,
            '--count' => 25,
            '--seed' => 2026,
        ])->assertExitCode(0);

        $this->assertSame(25, DB::table('payments')->where('is_demo', true)->where('source_system', 'simulation')->count());
        // Ningún pago simulado toca al cliente real
        $this->assertSame(0, DB::table('payments')->where('client_id', $this->client->id)->count());

        // Idempotencia: re-ejecutar no duplica referencias SIM-2026-*
        $this->artisan('escall:generate-demo-payments', [
            '--year' => 2026,
            '--count' => 25,
            '--seed' => 2026,
        ])->assertExitCode(0);
        $this->assertSame(25, DB::table('payments')->where('source_system', 'simulation')->count());

        // Lista de bases prohibidas incluye escarperu_control y escarperu_production
        $this->assertContains('escarperu_control', GenerateDemoPaymentsCommand::FORBIDDEN_DATABASES);
        $this->assertContains('escarperu_production', GenerateDemoPaymentsCommand::FORBIDDEN_DATABASES);
    }
}
