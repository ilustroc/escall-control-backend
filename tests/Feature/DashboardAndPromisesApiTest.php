<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AdvisorAndUserSeeder;
use Database\Seeders\ContactCatalogSeeder;
use Database\Seeders\OperationalDataSeeder;
use Database\Seeders\PortfolioSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardAndPromisesApiTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;
    protected User $advisorUser;
    protected string $adminToken;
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
        $this->advisorUser = User::where('email', 'asesor@escall.pe')->first();

        $this->adminToken = $this->adminUser->createToken('admin-test')->plainTextToken;
        $this->advisorToken = $this->advisorUser->createToken('advisor-test')->plainTextToken;
    }

    /**
     * El Administrador obtiene los KPIs del Dashboard y la estructura completa de indicadores.
     */
    public function test_admin_can_get_dashboard_kpis(): void
    {
        $response = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->getJson('/api/dashboard/kpis?period=202611');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'totalAssignedCustomers',
                    'totalAssignedAccounts',
                    'totalDebtAssigned',
                    'managedCustomers',
                    'unmanagedCustomers',
                    'totalInteractions',
                    'coveragePercent',
                    'intensity',
                    'contactabilityPercent',
                    'cdCount',
                    'ciCount',
                    'ilCount',
                    'ncCount',
                    'cdPercent',
                    'ciPercent',
                    'ilPercent',
                    'ncPercent',
                    'pdpCount',
                    'pdpTotalAmount',
                    'pdpCompliedCount',
                    'pdpCompliedAmount',
                    'pdpComplianceRate',
                    'customersWithPayment',
                    'totalPaidAmount',
                    'reconciledPaymentsCount',
                    'reconciledPaymentsAmount',
                    'hourlyEvolution',
                    'dailyEvolution',
                    'portfolioComparison',
                ],
            ]);

        $data = $response->json('data');

        // Validar fórmulas
        $this->assertGreaterThan(0, $data['totalAssignedCustomers']);
        $this->assertSame(
            $data['unmanagedCustomers'],
            $data['totalAssignedCustomers'] - $data['managedCustomers']
        );

        if ($data['totalAssignedCustomers'] > 0) {
            $expectedCoverage = round(($data['managedCustomers'] / $data['totalAssignedCustomers']) * 100, 1);
            $this->assertEquals($expectedCoverage, $data['coveragePercent']);
        }

        if ($data['managedCustomers'] > 0) {
            $expectedIntensity = round($data['totalInteractions'] / $data['managedCustomers'], 2);
            $this->assertEquals($expectedIntensity, $data['intensity']);
        }

        // Supervisor y Administrador ven la comparación de carteras
        $this->assertNotEmpty($data['portfolioComparison']);
    }

    /**
     * El Asesor tiene aislamiento estricto en el Dashboard: solo ve sus indicadores
     * y no tiene acceso a la comparación general de carteras.
     */
    public function test_advisor_can_only_get_own_dashboard_kpis(): void
    {
        // El asesor intenta solicitar datos de otro asesor (advisor_id=2)
        $response = $this->withHeader('Authorization', "Bearer {$this->advisorToken}")
            ->getJson('/api/dashboard/kpis?advisor_id=2');

        $response->assertStatus(200);
        $data = $response->json('data');

        // En el seeder, el asesor 1 (Juan Perez) tiene 4 clientes asignados y 3 gestiones
        $this->assertSame(4, $data['totalAssignedCustomers']);
        $this->assertSame(3, $data['totalInteractions']);

        // El asesor no recibe la comparativa general de carteras
        $this->assertEmpty($data['portfolioComparison']);
    }

    /**
     * El Administrador puede consultar el rendimiento de todos los asesores.
     */
    public function test_admin_can_get_advisors_performance(): void
    {
        $response = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->getJson('/api/advisors/performance');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'advisor' => [
                            'id',
                            'name',
                            'code',
                            'email',
                            'portfolioId',
                            'portfolioName',
                        ],
                        'assignedCustomers',
                        'managedCustomers',
                        'unmanagedCustomers',
                        'totalInteractions',
                        'intensity',
                        'cd',
                        'ci',
                        'il',
                        'nc',
                        'contactability',
                        'pdpCount',
                        'pdpAmount',
                        'paymentAmount',
                    ],
                ],
            ]);

        // Múltiples asesores en la respuesta para administración
        $this->assertGreaterThan(1, count($response->json('data')));
    }

    /**
     * El Asesor únicamente puede consultar su propia fila en rendimiento.
     */
    public function test_advisor_can_only_get_own_performance(): void
    {
        $response = $this->withHeader('Authorization', "Bearer {$this->advisorToken}")
            ->getJson('/api/advisors/performance');

        $response->assertStatus(200);
        $data = $response->json('data');

        // Solo retorna una única fila
        $this->assertCount(1, $data);
        $this->assertSame((string) $this->advisorUser->advisor_id, $data[0]['advisor']['id']);
    }

    /**
     * Consulta de promesas de pago con metadatos de estado y conciliación.
     */
    public function test_admin_can_list_promises_with_status_and_counts(): void
    {
        $response = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->getJson('/api/promises');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'customerId',
                        'customerName',
                        'customerDoc',
                        'advisorId',
                        'advisorName',
                        'portfolioId',
                        'portfolioName',
                        'accountId',
                        'interactionId',
                        'amount',
                        'promiseDate',
                        'creationDate',
                        'status',
                        'paymentId',
                        'paidAmount',
                        'notes',
                        'period',
                    ],
                ],
                'counts' => [
                    'todas',
                    'vigente',
                    'vence_hoy',
                    'vencida',
                    'cumplida',
                    'incumplida',
                    'montoTotal',
                ],
                'meta' => [
                    'current_page',
                    'per_page',
                    'total',
                ],
            ]);

        $this->assertGreaterThan(0, $response->json('counts.todas'));
    }

    /**
     * Filtrado por estado específico de promesa de pago.
     */
    public function test_promises_filter_by_status(): void
    {
        $response = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->getJson('/api/promises?status=cumplida');

        $response->assertStatus(200);
        $data = $response->json('data');

        foreach ($data as $promise) {
            $this->assertSame('cumplida', $promise['status']);
        }
    }

    /**
     * El Asesor solo consulta promesas de pago asignadas a él.
     */
    public function test_advisor_can_only_see_own_assigned_promises(): void
    {
        $response = $this->withHeader('Authorization', "Bearer {$this->advisorToken}")
            ->getJson('/api/promises?advisor_id=999');

        $response->assertStatus(200);
        $data = $response->json('data');

        foreach ($data as $promise) {
            $this->assertSame((string) $this->advisorUser->advisor_id, $promise['advisorId']);
        }
    }

    /**
     * Consulta con cartera inexistente no produce error 500 y retorna ceros consistentes.
     */
    public function test_division_by_zero_safety(): void
    {
        $response = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->getJson('/api/dashboard/kpis?portfolio_id=999999');

        $response->assertStatus(200);
        $data = $response->json('data');

        $this->assertSame(0, $data['totalAssignedCustomers']);
        $this->assertSame(0, $data['managedCustomers']);
        $this->assertSame(0.0, (float) $data['coveragePercent']);
        $this->assertSame(0.0, (float) $data['intensity']);
        $this->assertSame(0.0, (float) $data['contactabilityPercent']);
    }
}
