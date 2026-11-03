<?php

namespace Tests\Feature;

use App\Models\Advisor;
use App\Models\Assignment;
use App\Models\AssignmentPeriod;
use App\Models\Client;
use App\Models\ClientAccount;
use App\Models\ContactResult;
use App\Models\Interaction;
use App\Models\PaymentPromise;
use App\Models\Portfolio;
use App\Models\User;
use App\Services\ImportService;
use App\Services\LinkHistoricalInteractionsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AssignmentImportAndLinkageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RoleSeeder::class);
        $this->seed(\Database\Seeders\AdvisorAndUserSeeder::class);
        $this->seed(\Database\Seeders\PortfolioSeeder::class);
        $this->seed(\Database\Seeders\ContactCatalogSeeder::class);
        $this->seed(\Database\Seeders\AssignmentPeriodSeeder::class);
    }
    /**
     * Prueba que el importador procese las 24 columnas oficiales de asignación,
     * preserve ceros a la izquierda, admita múltiples cuentas por DNI y no invente asesores.
     */
    public function test_import_assignments_supports_full_schema_and_preserves_data(): void
    {
        $portfolio = Portfolio::firstOrCreate(['code' => 'MULTI_OCTUBRE_2026'], [
            'name' => 'MULTI_OCTUBRE_2026',
            'entity_id' => 1,
            'status' => 'activa',
        ]);

        $csvContent = implode("\n", [
            'CADENA,DOCUMENTO,TITULAR,AÑO_CASTIGO,DPTO,EDAD,SEXO,ESTADO_CIVIL,SEGMENTO,MC,SITUACION,MEJOR_REACCION,CEL,ULTIMA_GESTION,CEL2,MEJOR_GESTION,CEL3,ENTIDAD,COSECHA,CAPITAL,INTERESES,DEUDA_TOTAL,ACUM_PAGO,ESTADO_PAGO',
            'CAD-001,08147346,JUAN DEMO CASTRO,2023,LIMA,42,M,SOLTERO,ALTO,MC1,VIGENTE,REAC_1,0987654321,2026-10-15,0912345678,MEJ_1,0955555555,MULTI_OCTUBRE_2026,2023-Q1,1500.00,300.00,1800.00,250.00,PENDIENTE',
            'CAD-002,08147346,JUAN DEMO CASTRO,2023,LIMA,42,M,SOLTERO,ALTO,MC1,VIGENTE,REAC_1,0987654321,2026-10-15,,MEJ_1,,MULTI_OCTUBRE_2026,2023-Q2,800.00,120.00,920.00,0.00,PENDIENTE',
        ]);

        $importService = app(ImportService::class);
        $import = $importService->processAssignments($csvContent, 'test_sample.csv', '202610');

        $this->assertEquals(2, $import->valid_rows);
        $this->assertEquals(0, $import->observed_rows);

        // 1. Cliente único con DNI preservando ceros a la izquierda
        $client = Client::where('document_number', '08147346')->first();
        $this->assertNotNull($client);
        $this->assertEquals('08147346', $client->document_number);
        $this->assertEquals('JUAN DEMO CASTRO', $client->full_name);
        $this->assertEquals('LIMA', $client->department);
        $this->assertEquals('0987654321', $client->phone);

        // 2. Múltiples cuentas para el mismo DNI
        $accounts = ClientAccount::where('client_id', $client->id)->get();
        $this->assertCount(2, $accounts);
        $acc1 = $accounts->firstWhere('account_number', 'CAD-001');
        $this->assertNotNull($acc1);
        $this->assertEquals(1800.00, (float) $acc1->total_debt);
        $this->assertEquals(250.00, (float) $acc1->accumulated_payment);
        $this->assertEquals('2023-Q1', $acc1->debt_age_bucket);

        // 3. Asesor NO inventado (advisor_id debe ser null al no venir en el archivo)
        $assignment = Assignment::where('client_account_id', $acc1->id)->first();
        $this->assertNotNull($assignment);
        $this->assertNull($assignment->advisor_id);
    }

    /**
     * Prueba la vinculación idempotente de gestiones históricas por documento, cartera y periodo.
     */
    public function test_link_historical_interactions_respects_portfolio_and_period(): void
    {
        $portfolio = Portfolio::firstOrCreate(['code' => 'TEST_PORTFOLIO'], [
            'name' => 'TEST_PORTFOLIO',
            'entity_id' => 1,
            'status' => 'activa',
        ]);

        $otherPortfolio = Portfolio::firstOrCreate(['code' => 'OTHER_PORTFOLIO'], [
            'name' => 'OTHER_PORTFOLIO',
            'entity_id' => 1,
            'status' => 'activa',
        ]);

        // Crear periodo de asignación 202610
        $periodOct = AssignmentPeriod::firstOrCreate(['code' => '202610'], [
            'name' => 'Octubre 2026',
            'start_date' => '2026-10-01',
            'end_date' => '2026-10-31',
            'is_active' => true,
        ]);

        // Crear cliente con cuenta asignada en TEST_PORTFOLIO periodo 202610
        $doc = '77889900';
        $client = Client::create([
            'document_type' => 'DNI',
            'document_number' => $doc,
            'full_name' => 'TITULAR PRUEBA VINCULACION',
        ]);

        $acc = ClientAccount::create([
            'client_id' => $client->id,
            'portfolio_id' => $portfolio->id,
            'account_number' => 'CAD-TEST-1',
            'total_debt' => 1000.00,
        ]);

        Assignment::create([
            'client_account_id' => $acc->id,
            'assignment_period_id' => $periodOct->id,
            'assigned_at' => Carbon::now(),
            'status' => 'vigente',
        ]);

        // 1. Gestión que COINCIDE en DNI, cartera y periodo (Octubre 2026)
        $interactionMatching = Interaction::create([
            'source_fingerprint' => hash('sha256', 'test_match_' . uniqid()),
            'managed_at' => Carbon::parse('2026-10-15 10:30:00'),
            'client_id' => null,
            'advisor_id' => 1,
            'portfolio_id' => $portfolio->id,
            'portfolio_code_raw' => 'TEST_PORTFOLIO',
            'document_number' => $doc,
            'contact_result_id' => 4, // Promesa de pago
            'is_valid' => true,
        ]);

        $promise = PaymentPromise::create([
            'interaction_id' => $interactionMatching->id,
            'client_id' => null,
            'advisor_id' => 1,
            'portfolio_id' => $portfolio->id,
            'promise_date' => '2026-10-25',
            'amount' => 500.00,
            'status' => 'pendiente',
        ]);

        // 2. Gestión con MISMO DNI pero en OTRA CARTERA
        $interactionWrongPortfolio = Interaction::create([
            'source_fingerprint' => hash('sha256', 'test_wrong_port_' . uniqid()),
            'managed_at' => Carbon::parse('2026-10-15 11:30:00'),
            'client_id' => null,
            'advisor_id' => 1,
            'portfolio_id' => $otherPortfolio->id,
            'portfolio_code_raw' => 'OTHER_PORTFOLIO',
            'document_number' => $doc,
            'contact_result_id' => 15,
            'is_valid' => true,
        ]);

        // 3. Gestión con MISMO DNI y misma cartera pero en OTRO PERIODO (Agosto 2026)
        $interactionWrongPeriod = Interaction::create([
            'source_fingerprint' => hash('sha256', 'test_wrong_per_' . uniqid()),
            'managed_at' => Carbon::parse('2026-08-10 12:30:00'),
            'client_id' => null,
            'advisor_id' => 1,
            'portfolio_id' => $portfolio->id,
            'portfolio_code_raw' => 'TEST_PORTFOLIO',
            'document_number' => $doc,
            'contact_result_id' => 15,
            'is_valid' => true,
        ]);

        $service = app(LinkHistoricalInteractionsService::class);
        $stats = $service->linkUnlinkedInteractions(periodCode: '202610');

        // Verificaciones
        $interactionMatching->refresh();
        $this->assertEquals($client->id, $interactionMatching->client_id, 'La gestión coincidente debe vincularse al cliente.');

        $promise->refresh();
        $this->assertEquals($client->id, $promise->client_id, 'La promesa de pago asociada debe vincularse al cliente.');

        $interactionWrongPortfolio->refresh();
        $this->assertNull($interactionWrongPortfolio->client_id, 'Gestión con cartera no asignada no debe vincularse.');

        $interactionWrongPeriod->refresh();
        $this->assertNull($interactionWrongPeriod->client_id, 'Gestión de otro periodo no debe vincularse a la asignación de octubre.');
    }

    /**
     * Verifica que la importación de la muestra de octubre con 24 columnas
     * reconozca ESTADO y ESTADO_PAGO sin pérdida de información, y sea 100% idempotente.
     */
    public function test_october_sample_import_and_linkage_is_fully_idempotent(): void
    {
        $portfolio = Portfolio::firstOrCreate(['code' => 'MULTI_OCTUBRE_2026'], [
            'name' => 'MULTI_OCTUBRE_2026',
            'entity_id' => 1,
            'active' => true,
        ]);

        $sampleCsv = implode("\n", [
            'CADENA,DOCUMENTO,TITULAR,AÑO_CASTIGO,DPTO,EDAD,SEXO,ESTADO_CIVIL,SEGMENTO,MC,SITUACION,MEJOR_REACCION,CEL,ULTIMA_GESTION,CEL2,MEJOR_GESTION,CEL3,ENTIDAD,COSECHA,CAPITAL,INTERESES,DEUDA_TOTAL,ACUM_PAGO,ESTADO,ESTADO_PAGO',
            'CAD-OCT-001,47827575,LIZBETH MOZOMBITE RAMIREZ,2023,LIMA,34,F,SOLTERA,MEDIO,MC2,ACTIVO,REAC_1,989940977,2026-10-15,,,,MULTI_OCTUBRE_2026,2023-Q3,2400.00,450.00,2850.00,300.00,VIGENTE,PENDIENTE',
            'CAD-OCT-002,29483743,VICTOR RAUL HERRERA GOMEZ,2022,AREQUIPA,48,M,CASADO,ALTO,MC1,ACTIVO,REAC_2,996391367,2026-10-18,,,,MULTI_OCTUBRE_2026,2022-Q4,5100.00,980.00,6080.00,500.00,VIGENTE,PENDIENTE',
            'CAD-OCT-003,40238465,MARIBEL SANTOS QUISPE,2024,CUSCO,41,F,CONVIVIENTE,MEDIO,MC3,ACTIVO,REAC_3,981182143,2026-10-20,,,,MULTI_OCTUBRE_2026,2024-Q1,1800.00,220.00,2020.00,0.00,VIGENTE,CONVENIO',
            'CAD-OCT-004,08147346,CESAR AUGUSTO VARGAS ROJAS,2023,LIMA,52,M,CASADO,VIP,MC1,ACTIVO,REAC_1,943453834,2026-10-22,,,,MULTI_OCTUBRE_2026,2023-Q2,7200.00,1350.00,8550.00,1200.00,VIGENTE,PENDIENTE',
            'CAD-OCT-005,44055642,GLORIA ESPERANZA LOPEZ DIAZ,2024,TRUJILLO,38,F,SOLTERA,BAJO,MC4,ACTIVO,REAC_4,991868039,2026-10-25,,,,MULTI_OCTUBRE_2026,2024-Q2,950.00,140.00,1090.00,0.00,VIGENTE,CANCELADO',
        ]);

        $importService = app(ImportService::class);

        // 1. Primera importación
        $import1 = $importService->processAssignments($sampleCsv, 'muestra_octubre.csv', '202610');
        $this->assertEquals(5, $import1->valid_rows);
        $this->assertEquals(0, $import1->observed_rows);

        $clientCount1 = Client::where('is_demo', false)->count();
        $accountCount1 = ClientAccount::where('is_demo', false)->count();
        $assignmentCount1 = Assignment::where('is_demo', false)->count();

        $this->assertEquals(5, $clientCount1);
        $this->assertEquals(5, $accountCount1);
        $this->assertEquals(5, $assignmentCount1);

        // Verificar que ESTADO y ESTADO_PAGO conviven correctamente sin pisarse
        $accCesar = ClientAccount::with('assignments')->where('account_number', 'CAD-OCT-004')->first();
        $this->assertNotNull($accCesar);
        $this->assertEquals('activa', $accCesar->status);
        $this->assertEquals('vigente', $accCesar->assignments->first()?->status);
        $this->assertEquals('PENDIENTE', $accCesar->payment_status, 'ESTADO_PAGO preservado en payment_status');

        $accGloria = ClientAccount::where('account_number', 'CAD-OCT-005')->first();
        $this->assertNotNull($accGloria);
        $this->assertEquals('CANCELADO', $accGloria->payment_status);

        // 2. Segunda importación del MISMO archivo (Idempotencia absoluta)
        $import2 = $importService->processAssignments($sampleCsv, 'muestra_octubre_reintento.csv', '202610');
        $this->assertEquals(5, $import2->valid_rows);

        $clientCount2 = Client::where('is_demo', false)->count();
        $accountCount2 = ClientAccount::where('is_demo', false)->count();
        $assignmentCount2 = Assignment::where('is_demo', false)->count();

        $this->assertEquals($clientCount1, $clientCount2, 'No se deben duplicar clientes al re-importar.');
        $this->assertEquals($accountCount1, $accountCount2, 'No se deben duplicar cuentas al re-importar.');
        $this->assertEquals($assignmentCount1, $assignmentCount2, 'No se deben duplicar asignaciones al re-importar.');
    }

    /**
     * Comprueba el catálogo de carteras con TEC CENTER y KP INVEST como carteras internas.
     */
    public function test_carteras_catalog_returns_internal_business_portfolios(): void
    {
        $admin = User::where('email', 'admin@escall.pe')->first();

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/catalogs/carteras?type=internal&exclude_demo=true');

        $response->assertStatus(200);
        $data = $response->json('data');

        $codes = collect($data)->pluck('code')->all();
        $this->assertContains('TEC_CENTER', $codes);
        $this->assertContains('KP_INVEST', $codes);
        $this->assertNotContains('CARTERA_A', $codes);

        $tec = collect($data)->firstWhere('code', 'TEC_CENTER');
        $this->assertEquals('internal', $tec['type']);
        $this->assertEquals('TEC CENTER', $tec['name']);
    }

    /**
     * Comprueba la descarga de la plantilla oficial con exactamente las 24 columnas oficiales y UTF-8 BOM.
     */
    public function test_official_template_download_has_exact_24_columns(): void
    {
        $admin = User::where('email', 'admin@escall.pe')->first();

        $response = $this->actingAs($admin, 'sanctum')
            ->get('/api/imports/template/asignaciones');

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        $content = $response->getContent();
        // UTF-8 BOM presente
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);

        // Cabeceras exactas
        $lines = explode("\r\n", $content);
        $headerLine = str_replace("\xEF\xBB\xBF", '', $lines[0]);
        $headers = explode(',', $headerLine);

        $expectedColumns = ImportService::getOfficialColumns();
        $this->assertEquals(24, count($headers));
        $this->assertEquals($expectedColumns, $headers);

        // No debe contener campos inventados
        $this->assertNotContains('asesor_codigo', $headers);
        $this->assertNotContains('cartera_codigo', $headers);
        $this->assertNotContains('direccion', $headers);
    }

    /**
     * Comprueba importación a TEC CENTER y KP INVEST con entidad financiera vinculada y sin asesor inventado.
     */
    public function test_import_assignments_to_tec_center_and_kp_invest_with_financial_entities(): void
    {
        $tecCenter = Portfolio::firstOrCreate(['code' => 'TEC_CENTER'], [
            'name' => 'TEC CENTER',
            'type' => 'internal',
            'active' => true,
        ]);

        $kpInvest = Portfolio::firstOrCreate(['code' => 'KP_INVEST'], [
            'name' => 'KP INVEST',
            'type' => 'internal',
            'active' => true,
        ]);

        $csvContent = implode("\n", [
            'CADENA,DOCUMENTO,TITULAR,AÑO_CASTIGO,DPTO,EDAD,SEXO,ESTADO_CIVIL,SEGMENTO,MC,SITUACION,MEJOR_REACCION,CEL,ULTIMA_GESTION,CEL2,MEJOR_GESTION,CEL3,ENTIDAD,COSECHA,CAPITAL,INTERESES,DEUDA_TOTAL,ACUM_PAGO,ESTADO_PAGO',
            'CAD-TEC-1,71234567,DEUDOR TEC CENTER,2024,LIMA,30,M,SOLTERO,PRIME,MC1,ACTIVO,CONTESTA,987111222,2026-10-10,,,,BCP,202401,3000.00,450.00,3450.00,0.00,PENDIENTE',
            'CAD-KP-1,72345678,DEUDOR KP INVEST,2024,AREQUIPA,35,F,CASADA,SUBPRIME,MC2,ACTIVO,TITULAR,987333444,2026-10-12,,,,INTERBANK,202402,5000.00,800.00,5800.00,200.00,VIGENTE',
        ]);

        $importService = app(ImportService::class);

        // Importación hacia TEC CENTER
        $importTec = $importService->processAssignments($csvContent, 'tec_import.csv', '202610', 'TEC_CENTER');
        $this->assertEquals(2, $importTec->valid_rows);

        $accTec = ClientAccount::with(['portfolio', 'entity', 'assignments'])->where('account_number', 'CAD-TEC-1')->first();
        $this->assertNotNull($accTec);
        $this->assertEquals($tecCenter->id, $accTec->portfolio_id);
        $this->assertEquals('TEC CENTER', $accTec->portfolio->name);
        $this->assertEquals('BCP', $accTec->entity->name);
        $this->assertNull($accTec->assignments->first()?->advisor_id);

        // Importación hacia KP INVEST
        $importKp = $importService->processAssignments($csvContent, 'kp_import.csv', '202610', $kpInvest);
        $this->assertEquals(2, $importKp->valid_rows);

        $accKp = ClientAccount::with(['portfolio', 'entity', 'assignments'])->where('account_number', 'CAD-KP-1')->where('portfolio_id', $kpInvest->id)->first();
        $this->assertNotNull($accKp);
        $this->assertEquals($kpInvest->id, $accKp->portfolio_id);
        $this->assertEquals('KP INVEST', $accKp->portfolio->name);
        $this->assertEquals('INTERBANK', $accKp->entity->name);
        $this->assertNull($accKp->assignments->first()?->advisor_id);
    }

    /**
     * Comprueba que gestiones de carteras CRM técnicas (ej. EXPERTIS_OCTUBRE_2026)
     * SIN homologar NO se vinculan a cuentas de carteras comerciales (TEC CENTER),
     * permaneciendo pendientes sin vinculación forzada.
     */
    public function test_crm_source_interactions_without_homologation_do_not_link_to_business_portfolios(): void
    {
        $tecCenter = Portfolio::firstOrCreate(['code' => 'TEC_CENTER'], [
            'name' => 'TEC CENTER',
            'type' => 'internal',
            'active' => true,
        ]);

        $expertisSource = Portfolio::firstOrCreate(['code' => 'EXPERTIS_OCTUBRE_2026'], [
            'name' => 'EXPERTIS_OCTUBRE_2026',
            'type' => 'crm_source',
            'internal_portfolio_id' => null, // SIN homologación
            'active' => true,
        ]);

        $periodOct = AssignmentPeriod::firstOrCreate(['code' => '202610'], [
            'name' => 'Octubre 2026',
            'start_date' => '2026-10-01',
            'end_date' => '2026-10-31',
            'is_active' => true,
        ]);

        $doc = '60123456';
        $client = Client::create([
            'document_type' => 'DNI',
            'document_number' => $doc,
            'full_name' => 'CLIENTE PRUEBA SIN HOMOLOGAR',
        ]);

        $acc = ClientAccount::create([
            'client_id' => $client->id,
            'portfolio_id' => $tecCenter->id,
            'account_number' => 'CAD-TEC-TEST',
            'total_debt' => 1200.00,
        ]);

        Assignment::create([
            'client_account_id' => $acc->id,
            'assignment_period_id' => $periodOct->id,
            'assigned_at' => Carbon::now(),
            'status' => 'vigente',
        ]);

        // Gestión procedente del CRM con cartera técnica EXPERTIS_OCTUBRE_2026
        $interaction = Interaction::create([
            'source_fingerprint' => hash('sha256', 'test_expertis_unhomologated_' . uniqid()),
            'managed_at' => Carbon::parse('2026-10-14 09:15:00'),
            'client_id' => null,
            'advisor_id' => 1,
            'portfolio_id' => $expertisSource->id,
            'portfolio_code_raw' => 'EXPERTIS_OCTUBRE_2026',
            'document_number' => $doc,
            'contact_result_id' => 15,
            'is_valid' => true,
        ]);

        $linkService = app(LinkHistoricalInteractionsService::class);
        $stats = $linkService->linkUnlinkedInteractions(periodCode: '202610');

        $interaction->refresh();
        $this->assertNull($interaction->client_id, 'No debe vincularse mientras la cartera técnica no esté homologada.');
        $this->assertGreaterThan(0, $stats['pending_portfolio_mismatch']);

        // Ahora formalizamos la homologación técnica -> comercial
        $expertisSource->update(['internal_portfolio_id' => $tecCenter->id]);

        // Re-ejecución idempotente
        $linkService->linkUnlinkedInteractions(periodCode: '202610');

        $interaction->refresh();
        $this->assertEquals($client->id, $interaction->client_id, 'Al contar con homologación formal, la gestión debe vincularse correctamente.');
    }
}
