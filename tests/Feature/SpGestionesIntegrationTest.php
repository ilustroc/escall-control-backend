<?php

namespace Tests\Feature;

use App\Models\ContactResult;
use App\Models\Interaction;
use App\Models\PaymentPromise;
use App\Models\SyncCursor;
use App\Models\SyncRun;
use App\Services\SpGestionesService;
use Carbon\Carbon;
use Database\Seeders\AdvisorAndUserSeeder;
use Database\Seeders\ContactCatalogSeeder;
use Database\Seeders\PortfolioSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SpGestionesIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected SpGestionesService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(ContactCatalogSeeder::class);
        $this->seed(AdvisorAndUserSeeder::class);
        $this->seed(PortfolioSeeder::class);

        $this->service = app(SpGestionesService::class);
    }

    /**
     * Verifica que el servicio procese gestiones válidas y genere promesas solo para PROMESA DE PAGO.
     */
    public function test_processing_rows_creates_interactions_and_derived_promises(): void
    {
        $cursor = SyncCursor::create(['source_name' => 'sp_gestiones']);
        $syncRun = SyncRun::create([
            'sync_cursor_id' => $cursor->id,
            'source_min_at' => Carbon::parse('2026-11-02 10:00:00'),
            'source_max_at' => Carbon::parse('2026-11-02 10:20:00'),
            'started_at' => Carbon::now(),
            'status' => 'running',
        ]);

        $rows = [
            // Fila 1: Promesa de pago con monto y fecha válidos
            [
                'fecha de gestión' => '2026-11-02 10:05:00',
                'dni' => '07894561', // Cero inicial estricto
                'teléfono' => '987112233',
                'tipo de contacto' => 'CONTACTO DIRECTO',
                'tipo de resultado' => 'PROMESA DE PAGO',
                'observación' => 'Titular acepta compromiso de pago para cancelar saldo.',
                'fecha pago' => Carbon::today('America/Lima')->addDays(2)->toDateString(),
                'monto pago' => '1200.00',
                'nombre' => 'JUAN PEREZ',
                'cartera' => 'CARTERA A',
            ],
            // Fila 2: Encargo en domicilio (Indirecto) con fecha vacía
            [
                'fecha de gestión' => '2026-11-02 10:10:00',
                'dni' => '45678912',
                'teléfono' => '965432109',
                'tipo de contacto' => 'INDIRECTO',
                'tipo de resultado' => 'ENCARGO EN DOMICILIO(PAPA, MAMA, HERMANOS, CONYUGUE)',
                'observación' => 'Se deja mensaje a familiar.',
                'fecha pago' => '0000-00-00',
                'monto pago' => '0.00',
                'nombre' => 'JUAN PEREZ',
                'cartera' => 'CARTERA A',
            ],
        ];

        $stats = $this->service->processRows($rows, $syncRun);

        $this->assertSame(2, $stats['fetched']);
        $this->assertSame(2, $stats['valid']);
        $this->assertSame(2, $stats['inserted']);
        $this->assertSame(0, $stats['duplicate']);

        // Verificar que el DNI conserva el cero inicial
        $int1 = Interaction::where('document_number', '07894561')->first();
        $this->assertNotNull($int1);
        $this->assertSame('07894561', $int1->document_number);
        $this->assertSame(ContactResult::PROMESA_DE_PAGO, $int1->contact_result_id);

        // Verificar que se derivó la promesa de pago
        $promise = PaymentPromise::where('interaction_id', $int1->id)->first();
        $this->assertNotNull($promise);
        $this->assertEquals(1200.00, $promise->amount);

        // Verificar que la gestión 2 mapeó al ID 10 y NO generó promesa
        $int2 = Interaction::where('document_number', '45678912')->first();
        $this->assertNotNull($int2);
        $this->assertSame(ContactResult::ENCARGO_EN_DOMICILIO, $int2->contact_result_id);
        $this->assertNull($int2->commitment_date_raw);
        $this->assertNull(PaymentPromise::where('interaction_id', $int2->id)->first());
    }

    /**
     * Verifica la deduplicación estricta por huella digital (idempotencia).
     */
    public function test_duplicate_rows_are_ignored_and_not_duplicated(): void
    {
        $cursor = SyncCursor::create(['source_name' => 'sp_gestiones']);
        $syncRun1 = SyncRun::create([
            'sync_cursor_id' => $cursor->id,
            'source_min_at' => Carbon::now()->subMinutes(15),
            'source_max_at' => Carbon::now(),
            'started_at' => Carbon::now(),
            'status' => 'running',
        ]);

        $rows = [
            [
                'fecha de gestión' => '2026-11-02 09:00:00',
                'dni' => '12345678',
                'teléfono' => '999888777',
                'tipo de contacto' => 'NO CONTACTO',
                'tipo de resultado' => 'NO CONTESTA',
                'observación' => 'Llamada no atendida.',
                'fecha pago' => '0000-00-00',
                'monto pago' => '0.00',
                'nombre' => 'JUAN PEREZ',
                'cartera' => 'CARTERA A',
            ],
        ];

        // Primera ejecución: debe insertar 1
        $stats1 = $this->service->processRows($rows, $syncRun1);
        $this->assertSame(1, $stats1['inserted']);
        $this->assertSame(0, $stats1['duplicate']);
        $this->assertSame(1, Interaction::count());

        // Segunda ejecución con mismo lote: debe detectar duplicado e ignorar inserción
        $syncRun2 = SyncRun::create([
            'sync_cursor_id' => $cursor->id,
            'source_min_at' => Carbon::now()->subMinutes(15),
            'source_max_at' => Carbon::now(),
            'started_at' => Carbon::now(),
            'status' => 'running',
        ]);

        $stats2 = $this->service->processRows($rows, $syncRun2);
        $this->assertSame(0, $stats2['inserted']);
        $this->assertSame(1, $stats2['duplicate']);
        $this->assertSame(1, Interaction::count());
    }
}
