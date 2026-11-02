<?php

namespace Tests\Feature;

use App\Models\Advisor;
use App\Models\FileImport;
use App\Models\OperationalAlert;
use App\Models\Payment;
use App\Models\PaymentPromise;
use App\Models\Role;
use App\Models\SystemParameter;
use App\Models\User;
use Database\Seeders\AdvisorAndUserSeeder;
use Database\Seeders\ContactCatalogSeeder;
use Database\Seeders\OperationalDataSeeder;
use Database\Seeders\PortfolioSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ComprehensiveIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;
    protected User $analystUser;
    protected User $advisorUser;
    protected string $adminToken;
    protected string $analystToken;
    protected string $advisorToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(ContactCatalogSeeder::class);
        $this->seed(AdvisorAndUserSeeder::class);
        $this->seed(PortfolioSeeder::class);
        $this->seed(OperationalDataSeeder::class);

        $this->adminUser = User::where('email', 'admin@escall.pe')->first();
        $this->analystUser = User::where('email', 'analista@escall.pe')->first();
        $this->advisorUser = User::where('email', 'asesor@escall.pe')->first();

        $this->adminToken = $this->adminUser->createToken('admin-test')->plainTextToken;
        $this->analystToken = $this->analystUser->createToken('analyst-test')->plainTextToken;
        $this->advisorToken = $this->advisorUser->createToken('advisor-test')->plainTextToken;
    }

    /**
     * FASE 3: Consulta de pagos con resumen de recaudación y conciliación.
     */
    public function test_payments_index_returns_summary_and_items(): void
    {
        $response = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->getJson('/api/payments');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'customerId',
                        'customerName',
                        'customerDoc',
                        'amount',
                        'paymentDate',
                        'channel',
                        'operationNumber',
                        'reconciled',
                    ],
                ],
                'summary' => [
                    'totalAmount',
                    'totalCount',
                    'uniquePayingClients',
                    'reconciledCount',
                    'unmatchedCount',
                ],
            ]);

        $this->assertGreaterThan(0, $response->json('summary.totalCount'));
    }

    /**
     * FASE 3: Conciliación manual de un pago no conciliado con una promesa de pago.
     */
    public function test_payments_manual_reconcile(): void
    {
        // Crear un pago nuevo pendiente
        $payment = Payment::create([
            'client_id' => 1,
            'portfolio_id' => 1,
            'advisor_id' => 1,
            'amount' => 500.00,
            'payment_date' => '2026-11-02',
            'operation_number' => 'OP-TEST-999',
            'reconciliation_status' => Payment::STATUS_UNMATCHED,
            'reconciled' => false,
        ]);

        $promise = PaymentPromise::where('status', '!=', PaymentPromise::STATUS_CUMPLIDA)->first();

        $response = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->postJson('/api/payments/reconcile', [
                'payment_id' => $payment->id,
                'payment_promise_id' => $promise->id,
                'notes' => 'Conciliación forzada de prueba',
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'message' => 'Pago conciliado exitosamente con la promesa de pago.',
            ]);

        $this->assertTrue((bool) $payment->fresh()->reconciled);
        $this->assertSame(PaymentPromise::STATUS_CUMPLIDA, $promise->fresh()->status);
    }

    /**
     * FASE 3: Asesor no tiene autorización para conciliar pagos (403 Forbidden).
     */
    public function test_advisor_cannot_reconcile_payments(): void
    {
        $payment = Payment::first();
        $promise = PaymentPromise::first();

        $response = $this->withHeader('Authorization', "Bearer {$this->advisorToken}")
            ->postJson('/api/payments/reconcile', [
                'payment_id' => $payment->id,
                'payment_promise_id' => $promise->id,
            ]);

        $response->assertStatus(403);
    }

    /**
     * FASE 4: Importación de asignaciones en formato texto/CSV.
     */
    public function test_import_assignments_creates_records_and_audit(): void
    {
        $csvContent = "DOCUMENTO;TITULAR;CADENA;DEUDA_TOTAL;CAPITAL;INTERESES;ENTIDAD;ASESOR;TELEFONO\n"
            . "09876543;MARIA ELENA ROJAS;ACC-TEST-001;3500.00;3000.00;500.00;CARTERA A;JUAN PEREZ;988776655\n"
            . ";CLIENTE SIN DOC;ACC-TEST-002;1200.00;1000.00;200.00;CARTERA B;JUAN PEREZ;911223344\n";

        $response = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->postJson('/api/imports/assignments', [
                'content' => $csvContent,
                'period' => '202611',
                'file_name' => 'asignaciones_prueba.csv',
            ]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'totalRows',
                    'validRows',
                    'observedRows',
                    'status',
                ],
            ]);

        $importId = (int) $response->json('data.id');
        $this->assertSame(2, $response->json('data.totalRows'));
        $this->assertSame(1, $response->json('data.validRows'));
        $this->assertSame(1, $response->json('data.observedRows'));

        // Comprobar observaciones
        $obsResponse = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->getJson("/api/imports/{$importId}/observations");
        $obsResponse->assertStatus(200);
        $this->assertNotEmpty($obsResponse->json('data'));
    }

    /**
     * FASE 5: Sincronización automática de gestiones (estado del cursor y reintento).
     */
    public function test_sync_status_and_retry(): void
    {
        $statusResp = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->getJson('/api/sync/status');

        $statusResp->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'sourceName',
                    'status',
                    'isDelayed',
                    'cadenceMinutes',
                    'overlapMinutes',
                ],
            ]);

        // Reintento manual forzando simulación si no hay CRM remoto
        $retryResp = $this->withHeader('Authorization', "Bearer {$this->analystToken}")
            ->postJson('/api/sync/retry', ['simulate' => true]);

        $retryResp->assertStatus(200)
            ->assertJson([
                'message' => 'Ventana de sincronización ejecutada.',
            ]);

        // Historial de sincronizaciones
        $runsResp = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->getJson('/api/sync/runs');
        $runsResp->assertStatus(200);
        $this->assertGreaterThan(0, $runsResp->json('meta.total'));
    }

    /**
     * FASE 6: Alertas operativas y confirmación (ack).
     */
    public function test_alerts_index_and_acknowledge(): void
    {
        $alertsResp = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->getJson('/api/alerts');

        $alertsResp->assertStatus(200);
        $alerts = $alertsResp->json('data');
        $this->assertNotEmpty($alerts);

        $alertId = $alerts[0]['id'];

        $ackResp = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->postJson("/api/alerts/{$alertId}/ack");

        $ackResp->assertStatus(200)
            ->assertJson([
                'data' => [
                    'isAcknowledged' => true,
                ],
            ]);
    }

    /**
     * FASE 7: Vista previa y exportación de reportes.
     */
    public function test_reports_preview_and_export(): void
    {
        $previewResp = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->getJson('/api/reports/preview?type=resumen&period=202611');

        $previewResp->assertStatus(200)
            ->assertJsonStructure([
                'type',
                'data' => [
                    '*' => [
                        'indicador',
                        'valor',
                        'criterio',
                    ],
                ],
            ]);

        $exportResp = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->get('/api/reports/export?type=resumen&period=202611');

        $exportResp->assertStatus(200);
        $this->assertStringContainsString('text/csv', $exportResp->headers->get('content-type'));
    }

    /**
     * FASE 8: Administración de usuarios y parámetros operativos.
     */
    public function test_admin_users_and_parameters_management(): void
    {
        // 1. Listar usuarios
        $usersResp = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->getJson('/api/admin/users');

        $usersResp->assertStatus(200)
            ->assertJsonStructure([
                'data',
                'roles',
            ]);

        // 2. Crear usuario
        $createUserResp = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->postJson('/api/admin/users', [
                'name' => 'Supervisor Norte',
                'email' => 'sup.norte@escall.pe',
                'password' => 'Password2026*',
                'role_id' => 2, // Supervisor
                'active' => true,
            ]);

        $createUserResp->assertStatus(201);
        $newUserId = $createUserResp->json('data.id');

        // 3. Modificar estado
        $toggleResp = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->patchJson("/api/admin/users/{$newUserId}/toggle-status");

        $toggleResp->assertStatus(200)
            ->assertJson(['data' => ['active' => false]]);

        // 4. Parámetros del sistema
        $paramsResp = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->getJson('/api/admin/parameters');

        $paramsResp->assertStatus(200);
        $paramId = $paramsResp->json('data.0.id');

        $updateParamResp = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->putJson("/api/admin/parameters/{$paramId}", [
                'value' => '20',
            ]);

        $updateParamResp->assertStatus(200);
    }

    /**
     * FASE 8: El Asesor no puede acceder a endpoints administrativos (403).
     */
    public function test_advisor_cannot_access_admin_endpoints(): void
    {
        $response = $this->withHeader('Authorization', "Bearer {$this->advisorToken}")
            ->getJson('/api/admin/users');

        $response->assertStatus(403);

        $paramResponse = $this->withHeader('Authorization', "Bearer {$this->advisorToken}")
            ->getJson('/api/admin/parameters');

        $paramResponse->assertStatus(403);
    }
}
