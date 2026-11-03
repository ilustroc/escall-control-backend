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

class CatalogsAndInteractionsApiTest extends TestCase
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
     * Prueba catálogo de carteras y entidades bancarias.
     */
    public function test_catalogs_carteras_returns_active_portfolios(): void
    {
        $response = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->getJson('/api/catalogs/carteras');

        $response->assertStatus(200);
        $this->assertGreaterThanOrEqual(3, count($response->json('data')));
        $this->assertSame('CARTERA A', $response->json('data.0.name'));
    }

    /**
     * Prueba catálogo de 10 asesores.
     */
    public function test_catalogs_asesores_returns_advisors(): void
    {
        $response = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->getJson('/api/catalogs/asesores');

        $response->assertStatus(200);
        $this->assertCount(10, $response->json('data'));
    }

    /**
     * Prueba catálogo de 4 grupos y 15 tipificaciones oficiales.
     */
    public function test_catalogs_tipificaciones_returns_groups_and_15_results(): void
    {
        $response = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->getJson('/api/catalogs/tipificaciones');

        $response->assertStatus(200);
        $this->assertCount(4, $response->json('groups'));
        $this->assertCount(15, $response->json('results'));

        $pdp = collect($response->json('results'))->firstWhere('name', 'PROMESA DE PAGO');
        $this->assertNotNull($pdp);
        $this->assertTrue($pdp['generatesPromise']);
    }

    /**
     * Prueba listado paginado de gestiones (interactions).
     */
    public function test_interactions_listing_paginated(): void
    {
        $response = $this->withHeader('Authorization', "Bearer {$this->adminToken}")
            ->getJson('/api/interactions');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'customerDoc',
                        'advisorName',
                        'portfolioName',
                        'dateTime',
                        'contactType',
                        'typification',
                    ],
                ],
                'meta' => [
                    'current_page',
                    'per_page',
                    'total',
                ],
            ]);
    }

    /**
     * SEGURIDAD ESTRICTA: El asesor solo ve sus propias gestiones.
     */
    public function test_advisor_only_sees_own_interactions(): void
    {
        $response = $this->withHeader('Authorization', "Bearer {$this->advisorToken}")
            ->getJson('/api/interactions');

        $response->assertStatus(200);

        foreach ($response->json('data') as $int) {
            $this->assertSame('1', $int['advisorId']);
            $this->assertSame('Juan Perez', $int['advisorName']);
        }
    }
}
