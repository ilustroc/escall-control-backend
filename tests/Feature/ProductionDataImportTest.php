<?php

namespace Tests\Feature;

use App\Services\DatabaseGuard;
use Database\Seeders\ContactCatalogSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class ProductionDataImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([ContactCatalogSeeder::class]);
        $this->bootSyntheticProductionOrigin();
    }

    /**
     * Crea una base SQLite en memoria sintética con el esquema real de escarperu_production
     * y la enlaza como production_readonly (read_only = true).
     */
    protected function bootSyntheticProductionOrigin(): void
    {
        config([
            'database.connections.prod_etl_setup' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'read_only' => false,
            ],
        ]);

        $pdo = DB::connection('prod_etl_setup')->getPdo();
        $schema = Schema::connection('prod_etl_setup');

        $schema->create('carteras', function (Blueprint $table) {
            $table->increments('id');
            $table->string('nombre', 100);
            $table->boolean('activo')->default(true);
        });

        $schema->create('cartera_aliases', function (Blueprint $table) {
            $table->increments('id');
            $table->string('origen_cartera', 255);
            $table->unsignedInteger('cartera_id');
        });

        $schema->create('asignacion_versiones', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('cartera_id');
            $table->date('periodo');
            $table->unsignedInteger('version_number')->default(1);
            $table->boolean('is_active')->default(false);
        });

        $schema->create('asignaciones', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('cartera_id');
            $table->unsignedBigInteger('version_id');
            $table->date('periodo');
            $table->string('codigo', 150);
            $table->string('documento', 50);
            $table->string('nombre_cliente', 255)->nullable();
            $table->string('entidad', 255)->nullable();
            $table->string('departamento', 150)->nullable();
            $table->string('provincia', 150)->nullable();
            $table->string('distrito', 150)->nullable();
            $table->text('direccion')->nullable();
            $table->decimal('deuda_capital', 20, 6)->nullable();
            $table->decimal('deuda_total', 20, 6)->nullable();
            $table->decimal('descuento', 20, 6)->nullable();
            $table->string('estado_pago', 100)->nullable();
        });

        $schema->create('tipificaciones', function (Blueprint $table) {
            $table->smallIncrements('id');
            $table->string('codigo', 16);
            $table->string('descripcion', 150);
            $table->string('tipo_contacto', 32);
            $table->unsignedTinyInteger('peso');
            $table->boolean('activo')->default(true);
        });

        $schema->create('tipificaciones_homologaciones', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('tipificacion_original', 255);
            $table->string('tipificacion_normalizada', 255);
            $table->unsignedSmallInteger('tipificacion_id');
            $table->boolean('activo')->default(true);
        });

        $schema->create('gestiones_sp', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->dateTime('fecha_gestion');
            $table->string('documento', 64)->nullable();
            $table->string('telefono', 64)->nullable();
            $table->string('status', 255)->nullable();
            $table->string('tipificacion', 255)->nullable();
            $table->text('observacion')->nullable();
            $table->date('fecha_pago')->nullable();
            $table->decimal('monto_pago', 12, 2)->nullable();
            $table->string('nombre', 255)->nullable();
            $table->string('cartera', 255)->nullable();
            $table->json('extra_fields')->nullable();
        });

        $src = DB::connection('prod_etl_setup');
        $src->table('carteras')->insert(['id' => 1, 'nombre' => 'EXPERTIS', 'activo' => 1]);
        $src->table('cartera_aliases')->insert(['id' => 1, 'origen_cartera' => 'EXPERTIS_CASTIGO', 'cartera_id' => 1]);

        $src->table('asignacion_versiones')->insert([
            ['id' => 1, 'cartera_id' => 1, 'periodo' => '2026-11-01', 'version_number' => 1, 'is_active' => 0],
            ['id' => 2, 'cartera_id' => 1, 'periodo' => '2026-12-01', 'version_number' => 2, 'is_active' => 1],
        ]);

        // Incluye: ceros iniciales ('00412345'), versión histórica vs activa, y una fila inválida (sin documento)
        $src->table('asignaciones')->insert([
            [
                'id' => 1, 'cartera_id' => 1, 'version_id' => 1, 'periodo' => '2026-11-01',
                'codigo' => 'OP-001', 'documento' => '00412345', 'nombre_cliente' => 'TITULAR CEROS',
                'entidad' => 'BANCO SUR', 'departamento' => 'LIMA', 'deuda_capital' => 999.00, 'deuda_total' => 1111.00,
                'estado_pago' => 'SIN_PAGO',
            ],
            [
                'id' => 2, 'cartera_id' => 1, 'version_id' => 2, 'periodo' => '2026-12-01',
                'codigo' => 'OP-001', 'documento' => '00412345', 'nombre_cliente' => 'TITULAR CEROS',
                'entidad' => 'BANCO SUR', 'departamento' => 'LIMA', 'deuda_capital' => 1500.00, 'deuda_total' => 2100.50,
                'estado_pago' => 'PENDIENTE',
            ],
            [
                'id' => 3, 'cartera_id' => 1, 'version_id' => 2, 'periodo' => '2026-12-01',
                'codigo' => 'OP-002', 'documento' => '00412345', 'nombre_cliente' => 'TITULAR CEROS',
                'entidad' => 'BANCO SUR', 'departamento' => 'LIMA', 'deuda_capital' => 500.00, 'deuda_total' => 650.00,
                'estado_pago' => 'PENDIENTE',
            ],
            [
                'id' => 4, 'cartera_id' => 1, 'version_id' => 2, 'periodo' => '2026-12-01',
                'codigo' => 'OP-INVALIDA', 'documento' => '', 'nombre_cliente' => 'SIN DOC',
                'entidad' => 'BANCO SUR', 'departamento' => 'LIMA', 'deuda_capital' => 100.00, 'deuda_total' => 120.00,
                'estado_pago' => 'PENDIENTE',
            ],
        ]);

        $src->table('tipificaciones')->insert([
            ['id' => 1, 'codigo' => 'PDP', 'descripcion' => 'Promesa de Pago', 'tipo_contacto' => 'CONTACTO EFECTIVO', 'peso' => 1, 'activo' => 1],
            ['id' => 2, 'codigo' => 'NC1', 'descripcion' => 'No Contesta', 'tipo_contacto' => 'NO CONTACTO', 'peso' => 10, 'activo' => 1],
        ]);

        $src->table('tipificaciones_homologaciones')->insert([
            ['id' => 1, 'tipificacion_original' => 'COMPROMISO DE PAGO', 'tipificacion_normalizada' => 'COMPROMISO DE PAGO', 'tipificacion_id' => 1, 'activo' => 1],
            ['id' => 2, 'tipificacion_original' => 'NO CONTESTA TIMBRA', 'tipificacion_normalizada' => 'NO CONTESTA TIMBRA', 'tipificacion_id' => 2, 'activo' => 1],
        ]);

        // 2 gestiones legítimamente repetidas (mismo DNI, fecha y teléfono, distinto ID de origen),
        // 1 con cartera no mapeada, 1 con tipificación no homologable
        $src->table('gestiones_sp')->insert([
            [
                'id' => 101, 'fecha_gestion' => '2026-12-07 10:00:00', 'documento' => '00412345',
                'telefono' => '00999111222', 'status' => 'CONTACTO DIRECTO', 'tipificacion' => 'COMPROMISO DE PAGO',
                'observacion' => 'Primera promesa', 'fecha_pago' => '2026-12-12', 'monto_pago' => 400.00,
                'nombre' => 'TITULAR CEROS', 'cartera' => 'EXPERTIS_CASTIGO',
            ],
            [
                'id' => 102, 'fecha_gestion' => '2026-12-07 10:00:00', 'documento' => '00412345',
                'telefono' => '00999111222', 'status' => 'CONTACTO DIRECTO', 'tipificacion' => 'NO CONTESTA TIMBRA',
                'observacion' => 'Repetición legítima mismo minuto', 'fecha_pago' => null, 'monto_pago' => null,
                'nombre' => 'TITULAR CEROS', 'cartera' => 'EXPERTIS',
            ],
            [
                'id' => 103, 'fecha_gestion' => '2026-12-07 11:00:00', 'documento' => '00412345',
                'telefono' => '00999111222', 'status' => 'CONTACTO DIRECTO', 'tipificacion' => 'NO CONTESTA TIMBRA',
                'observacion' => 'Cartera desconocida', 'fecha_pago' => null, 'monto_pago' => null,
                'nombre' => 'TITULAR CEROS', 'cartera' => 'CARTERA_INEXISTENTE',
            ],
            [
                'id' => 104, 'fecha_gestion' => '2026-12-07 11:30:00', 'documento' => '00412345',
                'telefono' => '00999111222', 'status' => 'CONTACTO DIRECTO', 'tipificacion' => 'TIPIFICACION_SIN_HOMOLOGAR',
                'observacion' => 'Sin homologacion', 'fecha_pago' => null, 'monto_pago' => null,
                'nombre' => 'TITULAR CEROS', 'cartera' => 'EXPERTIS',
            ],
        ]);

        config([
            'database.connections.production_readonly' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'read_only' => true,
            ],
            'escall.production_readonly_connection' => 'production_readonly',
        ]);
        DB::purge('production_readonly');
        DB::connection('production_readonly')->setPdo($pdo);
        DB::connection('production_readonly')->setReadPdo($pdo);
    }

    public function test_dry_run_performs_zero_writes_to_destination(): void
    {
        $this->artisan('escall:import-production', ['--dry-run' => true])
            ->assertExitCode(0);

        $this->assertSame(0, DB::table('clients')->count());
        $this->assertSame(0, DB::table('client_accounts')->count());
        $this->assertSame(0, DB::table('interactions')->count());
        $this->assertSame(0, DB::table('payment_promises')->count());
        $this->assertSame(0, DB::table('production_import_runs')->count());
        $this->assertSame(0, DB::table('production_import_cursors')->count());
    }

    public function test_full_import_preserves_leading_zeros_repeated_interactions_promises_and_audits_rejections(): void
    {
        $this->artisan('escall:import-production', ['--only' => 'all', '--batch' => 100])
            ->assertExitCode(0);

        // 1. Cliente preservando ceros iniciales ('00412345') y teléfono con ceros iniciales
        $client = DB::table('clients')->where('document_number', '00412345')->first();
        $this->assertNotNull($client);
        $this->assertSame('00412345', $client->document_number);
        $this->assertSame('00999111222', $client->phone);
        $this->assertSame(0, (int) $client->is_demo);

        // 2. Cuentas: OP-001 (actualizada con saldo de versión activa 1500/2100.50) y OP-002 (500/650)
        $this->assertSame(2, DB::table('client_accounts')->count());
        $op1 = DB::table('client_accounts')->where('account_number', 'OP-001')->first();
        $this->assertEquals(1500.00, (float) $op1->capital_amount);
        $this->assertEquals(2100.50, (float) $op1->total_debt);
        $this->assertSame('activa', $op1->status);

        // 3. Asignaciones: no se inventó ningún asesor (advisor_id = null)
        $this->assertSame(3, DB::table('assignments')->count());
        $this->assertSame(0, DB::table('assignments')->whereNotNull('advisor_id')->count());

        // 4. Gestiones: ambas ocurrencias legítimamente repetidas (id 101 y 102) conservadas
        $this->assertSame(2, DB::table('interactions')->count());
        $this->assertSame(2, DB::table('interactions')->where('document_number', '00412345')->count());

        // 5. Promesa de pago creada para id=101, y CERO pagos efectivos inventados
        $this->assertSame(1, DB::table('payment_promises')->count());
        $this->assertSame(0, DB::table('payments')->count());

        // 6. Rechazos auditados sin PII (1 asignacion sin doc + 1 cartera invalida + 1 tipificacion sin homologar)
        $this->assertSame(3, DB::table('production_import_rejections')->count());
        $this->assertDatabaseHas('production_import_rejections', ['reason_code' => 'MISSING_IDENTIFIER']);
        $this->assertDatabaseHas('production_import_rejections', ['reason_code' => 'UNMAPPED_PORTFOLIO']);
        $this->assertDatabaseHas('production_import_rejections', ['reason_code' => 'UNMAPPED_TIPIFICACION']);

        $allRejectionsJson = DB::table('production_import_rejections')->get()->toJson();
        $this->assertStringNotContainsString('00412345', $allRejectionsJson);
        $this->assertStringNotContainsString('TITULAR CEROS', $allRejectionsJson);
    }

    public function test_import_is_idempotent_and_supports_cursor_resumption(): void
    {
        // Primera corrida parcial con --limit=2 sobre clients
        $this->artisan('escall:import-production', ['--only' => 'clients', '--batch' => 2, '--limit' => 2])
            ->assertExitCode(0);

        $cursor = DB::table('production_import_cursors')->where('cursor_key', 'asignaciones')->first();
        $this->assertNotNull($cursor);
        $this->assertSame(2, (int) $cursor->last_source_id);
        $this->assertSame(1, DB::table('client_accounts')->count()); // solo OP-001

        // Reanudación sin --reset-cursor procesa el resto (OP-002 + fila 4 rechazada)
        $this->artisan('escall:import-production', ['--only' => 'clients', '--batch' => 2])
            ->assertExitCode(0);

        $cursorAfter = DB::table('production_import_cursors')->where('cursor_key', 'asignaciones')->first();
        $this->assertSame(4, (int) $cursorAfter->last_source_id);
        $this->assertSame(2, DB::table('client_accounts')->count());

        // Re-ejecución completa con --reset-cursor debe ser 100% idempotente (0 duplicados)
        $this->artisan('escall:import-production', ['--only' => 'all', '--batch' => 100, '--reset-cursor' => true])
            ->assertExitCode(0);
        $this->artisan('escall:import-production', ['--only' => 'all', '--batch' => 100, '--reset-cursor' => true])
            ->assertExitCode(0);

        $this->assertSame(1, DB::table('clients')->count());
        $this->assertSame(2, DB::table('client_accounts')->count());
        $this->assertSame(2, DB::table('interactions')->count());
        $this->assertSame(1, DB::table('payment_promises')->count());
    }

    public function test_production_origin_remains_protected_and_mysql_uses_innodb(): void
    {
        $dbConfig = require base_path('config/database.php');
        $this->assertSame('InnoDB', $dbConfig['connections']['mysql']['engine']);
        $this->assertTrue($dbConfig['connections']['production_readonly']['read_only']);

        // Verificar que DatabaseGuard sigue bloqueando escrituras sobre production_readonly
        $this->expectException(RuntimeException::class);
        DatabaseGuard::assertReadOnlyQuery('DELETE FROM asignaciones', 'production_readonly');
    }
}
