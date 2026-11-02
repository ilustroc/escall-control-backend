<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\User;
use Database\Seeders\AdvisorAndUserSeeder;
use Database\Seeders\ContactCatalogSeeder;
use Database\Seeders\OperationalDataSeeder;
use Database\Seeders\PortfolioSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClientsApiTest extends TestCase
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
     * Administrador puede listar todos los clientes paginados.
     */
    public function test_admin_can_list_all_clients_paginated(): void
    {
        $response = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->getJson('/api/clients');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'documentType',
                        'documentNumber',
                        'fullName',
                        'phone',
                        'department',
                        'assignedAdvisorName',
                        'portfolioName',
                        'totalDebt',
                        'managementStatus',
                    ],
                ],
                'meta' => [
                    'current_page',
                    'per_page',
                    'total',
                ],
            ]);

        // En el seeder hay 5 clientes en total
        $this->assertSame(5, $response->json('meta.total'));
    }

    /**
     * Búsqueda por DNI retorna el cliente exacto.
     */
    public function test_search_by_dni_filters_clients(): void
    {
        $response = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->getJson('/api/clients?search=45892104');

        $response->assertStatus(200);
        $this->assertCount(1, $response->json('data'));
        $this->assertSame('45892104', $response->json('data.0.documentNumber'));
    }

    /**
     * SEGURIDAD ESTRICTA: El asesor SOLO puede ver los clientes que tiene asignados.
     */
    public function test_advisor_is_strictly_scoped_to_assigned_clients(): void
    {
        // En OperationalDataSeeder:
        // Juan Perez (advisor 1) tiene 4 clientes asignados.
        // Maria Rodriguez (advisor 2) tiene 1 cliente asignado (ROSA ELVIRA FLORES PAREDES - DNI 08765432).

        $response = $this->withHeader('Authorization', "Bearer {$this->advisorToken}")
            ->getJson('/api/clients');

        $response->assertStatus(200);
        $this->assertSame(4, $response->json('meta.total'));

        // Comprobar que ningún cliente devuelto pertenezca a otro asesor
        foreach ($response->json('data') as $client) {
            $this->assertSame('1', $client['assignedAdvisorId']);
            $this->assertNotSame('08765432', $client['documentNumber']);
        }
    }

    /**
     * SEGURIDAD ESTRICTA: El asesor NO puede burlar el filtro pasando advisor_id en query params.
     */
    public function test_advisor_cannot_bypass_isolation_via_query_params(): void
    {
        // El asesor intenta solicitar los clientes del asesor 2
        $response = $this->withHeader('Authorization', "Bearer {$this->advisorToken}")
            ->getJson('/api/clients?advisor_id=2');

        $response->assertStatus(200);
        // Debe ignorar advisor_id=2 y devolver únicamente los 4 clientes de Juan Perez
        $this->assertSame(4, $response->json('meta.total'));

        foreach ($response->json('data') as $client) {
            $this->assertSame('1', $client['assignedAdvisorId']);
        }
    }

    /**
     * Ficha 360°: Administrador puede consultar cualquier cliente.
     */
    public function test_admin_can_view_any_customer_360(): void
    {
        $rosa = Client::where('document_number', '08765432')->first(); // Asignada al asesor 2

        $response = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->getJson("/api/clients/{$rosa->id}");

        $response->assertStatus(200)
            ->assertJson([
                'data' => [
                    'id' => (string) $rosa->id,
                    'documentNumber' => '08765432',
                    'fullName' => 'ROSA ELVIRA FLORES PAREDES',
                ],
            ]);
    }

    /**
     * SEGURIDAD ESTRICTA: Asesor intentando acceder a la Ficha 360° de un cliente ajeno recibe 403 Forbidden.
     */
    public function test_advisor_accessing_unassigned_customer_receives_403_forbidden(): void
    {
        $rosa = Client::where('document_number', '08765432')->first(); // Asignada a Maria Rodriguez (advisor 2)

        $response = $this->withHeader('Authorization', "Bearer {$this->advisorToken}")
            ->getJson("/api/clients/{$rosa->id}");

        $response->assertStatus(403)
            ->assertJson([
                'message' => 'Acceso denegado: este cliente no pertenece a su cartera asignada.',
            ]);
    }

    /**
     * Ficha 360°: Asesor puede consultar su propio cliente asignado con detalle 360°.
     */
    public function test_advisor_can_view_own_assigned_customer_360(): void
    {
        $carlos = Client::where('document_number', '45892104')->first(); // Asignado a Juan Perez (advisor 1)

        $response = $this->withHeader('Authorization', "Bearer {$this->advisorToken}")
            ->getJson("/api/clients/{$carlos->id}");

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'documentNumber',
                    'fullName',
                    'totalDebt',
                    'accounts' => [
                        '*' => [
                            'id',
                            'accountNumber',
                            'portfolioName',
                            'totalDebt',
                        ],
                    ],
                    'interactions' => [
                        '*' => [
                            'id',
                            'dateTime',
                            'typification',
                        ],
                    ],
                    'promises' => [
                        '*' => [
                            'id',
                            'amount',
                            'status',
                        ],
                    ],
                    'payments',
                ],
            ]);
    }
}
