<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\DatabaseGuard;
use App\Services\Production\ProductionDataImportService;
use Database\Seeders\ContactCatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use PDOException;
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

    public function test_long_identifiers_entity_name_and_decimal_20_6_precision_are_preserved_without_truncation(): void
    {
        $longEntity = str_repeat('ENTIDAD_FINANCIERA_PERU_', 8).'SA'; // 194 chars (> 150)
        $longCode = 'OP-'.str_repeat('9876543210', 14); // 143 chars (> 50, <= 150)
        $longDoc = '000'.str_repeat('123456', 9); // 57 chars (> 20, <= 64)
        $longPhone = '0051'.str_repeat('9', 40); // 44 chars (> 30, <= 64)

        $src = DB::connection('prod_etl_setup');
        $src->table('asignaciones')->insert([
            'id' => 50, 'cartera_id' => 1, 'version_id' => 2, 'periodo' => '2026-12-01',
            'codigo' => $longCode, 'documento' => $longDoc, 'nombre_cliente' => 'TITULAR LONGITUD',
            'entidad' => $longEntity, 'departamento' => 'LIMA',
            'deuda_capital' => '123456.789123', 'deuda_total' => '234567.654321',
            'estado_pago' => 'PENDIENTE',
        ]);
        $src->table('gestiones_sp')->insert([
            'id' => 201, 'fecha_gestion' => '2026-12-07 12:00:00', 'documento' => $longDoc,
            'telefono' => $longPhone, 'status' => 'CONTACTO DIRECTO', 'tipificacion' => 'COMPROMÍSO – DE PAGO',
            'observacion' => 'Homologación con tilde y guion tipográfico',
            'fecha_pago' => '2026-12-20', 'monto_pago' => '987.654321',
            'nombre' => 'TITULAR LONGITUD', 'cartera' => 'EXPERTIS',
        ]);

        // Agregar homologación con guion normal para verificar normalización oficial
        $src->table('tipificaciones_homologaciones')->insert([
            'id' => 10, 'tipificacion_original' => 'COMPROMISO - DE PAGO', 'tipificacion_normalizada' => 'COMPROMISO - DE PAGO', 'tipificacion_id' => 1, 'activo' => 1,
        ]);

        $this->artisan('escall:import-production', ['--only' => 'all', '--batch' => 100])
            ->assertExitCode(0);

        $client = DB::table('clients')->where('document_number', $longDoc)->first();
        $this->assertNotNull($client);
        $this->assertSame($longDoc, $client->document_number);
        $this->assertSame($longPhone, $client->phone);

        $acc = DB::table('client_accounts')->where('account_number', $longCode)->first();
        $this->assertNotNull($acc);
        $this->assertSame($longCode, $acc->account_number);
        $this->assertSame($longEntity, $acc->entity_name_raw);
        $this->assertEqualsWithDelta(123456.789123, (float) $acc->capital_amount, 0.000001);
        $this->assertEqualsWithDelta(234567.654321, (float) $acc->total_debt, 0.000001);

        $int = DB::table('interactions')->where('document_number', $longDoc)->first();
        $this->assertNotNull($int);
        $this->assertSame($longPhone, $int->phone);
    }

    public function test_date_filtered_and_from_id_runs_do_not_advance_global_cursor_and_historical_never_overwrites_active(): void
    {
        // 1. Corrida filtrada por fecha NO debe avanzar el cursor global gestiones_sp
        $this->artisan('escall:import-production', [
            '--only' => 'interactions',
            '--from' => '2026-12-07',
            '--to' => '2026-12-07',
        ])->assertExitCode(0);

        $this->assertNull(DB::table('production_import_cursors')->where('cursor_key', 'gestiones_sp')->first());

        // 2. Importar clientes: fila 2 (activa 1500/2100.50) prevalece; agregar fila histórica posterior (id=60, version_id=1)
        $this->artisan('escall:import-production', ['--only' => 'clients'])->assertExitCode(0);

        DB::connection('prod_etl_setup')->table('asignaciones')->insert([
            'id' => 60, 'cartera_id' => 1, 'version_id' => 1, 'periodo' => '2026-11-01',
            'codigo' => 'OP-001', 'documento' => '00412345', 'nombre_cliente' => 'TITULAR CEROS',
            'entidad' => 'BANCO SUR', 'deuda_capital' => 1.00, 'deuda_total' => 2.00, 'estado_pago' => 'HISTORICO',
        ]);

        // Reprocesar desde --from-id=60 sin avanzar cursor global y sin sobrescribir cuenta activa
        $cursorBefore = (int) DB::table('production_import_cursors')->where('cursor_key', 'asignaciones')->value('last_source_id');
        $this->artisan('escall:import-production', ['--only' => 'clients', '--from-id' => 60])->assertExitCode(0);
        $cursorAfter = (int) DB::table('production_import_cursors')->where('cursor_key', 'asignaciones')->value('last_source_id');

        $this->assertSame($cursorBefore, $cursorAfter);
        $op1 = DB::table('client_accounts')->where('account_number', 'OP-001')->first();
        $this->assertSame('activa', $op1->status);
        $this->assertEquals(1500.00, (float) $op1->capital_amount);
    }

    public function test_exceptions_are_sanitized_without_pii_and_source_grants_are_strictly_verified(): void
    {
        $sqlEx = new QueryException(
            'mysql',
            "INSERT INTO clients (document_number, full_name) VALUES ('00412345', 'JUAN PEREZ')",
            ['00412345', 'JUAN PEREZ'],
            new PDOException('Duplicate entry 00412345')
        );
        $sanitized = ProductionDataImportService::sanitizeTechnicalError($sqlEx);
        $this->assertStringNotContainsString('00412345', $sanitized);
        $this->assertStringNotContainsString('JUAN PEREZ', $sanitized);
        $this->assertStringContainsString('DatabaseError', $sanitized);

        // Permisos válidos SELECT-only pasan
        ProductionDataImportService::assertGrantLinesAreReadOnly([
            "GRANT USAGE ON *.* TO `escarperu_ctrl_ro`@`localhost`",
            "GRANT SELECT ON `escarperu_production`.`asignaciones` TO `escarperu_ctrl_ro`@`localhost`",
        ], 'escarperu_production');

        // Permisos con escritura/ALL PRIVILEGES son rechazados
        $this->expectException(RuntimeException::class);
        ProductionDataImportService::assertGrantLinesAreReadOnly([
            "GRANT ALL PRIVILEGES ON `escarperu_production`.* TO `escarperu_admin`@`localhost`",
        ], 'escarperu_production');
    }

    public function test_unassigned_advisor_and_demo_account_receive_403_in_production_local_mode(): void
    {
        $this->seed([RoleSeeder::class]);
        $advisorRole = Role::where('name', Role::ADVISOR)->firstOrFail();
        $adminRole = Role::where('name', Role::ADMIN)->firstOrFail();

        $unassignedAdvisor = User::create([
            'name' => 'Asesor Sin Asignacion',
            'email' => 'asesor.sin@escallperu.com',
            'password' => Hash::make('StrongProdPass2026!'),
            'role_id' => $advisorRole->id,
            'advisor_id' => null,
            'active' => true,
        ]);

        $demoAdmin = User::create([
            'name' => 'Admin Demo Academico',
            'email' => 'admin@demo.test',
            'password' => Hash::make('StrongProdPass2026!'),
            'role_id' => $adminRole->id,
            'active' => true,
        ]);

        // Simular APP_ENV=production con ESCALL_DATA_SOURCE=local
        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';
        config(['escall.data_source' => 'local']);

        try {
            foreach ([
                '/api/clients',
                '/api/interactions',
                '/api/promises',
                '/api/documents',
                '/api/reports/preview',
                '/api/dashboard/kpis',
            ] as $endpoint) {
                $this->actingAs($unassignedAdvisor, 'sanctum')
                    ->getJson($endpoint)
                    ->assertStatus(403);

                $this->actingAs($demoAdmin, 'sanctum')
                    ->getJson($endpoint)
                    ->assertStatus(403);
            }
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }

    public function test_technical_campaigns_exclusive_shared_historical_clients_and_commercial_isolation(): void
    {
        $src = DB::connection('prod_etl_setup');

        // Agregar KP INVEST (id=2) y TEC CENTER (id=3)
        $src->table('carteras')->insert([
            ['id' => 2, 'nombre' => 'KP INVEST', 'activo' => 1],
            ['id' => 3, 'nombre' => 'TEC CENTER', 'activo' => 1],
        ]);

        // Versiones activas por mes para pruebas de aislamiento temporal
        $src->table('asignacion_versiones')->insert([
            ['id' => 20, 'cartera_id' => 2, 'periodo' => '2026-11-01', 'version_number' => 1, 'is_active' => 1],
            ['id' => 21, 'cartera_id' => 3, 'periodo' => '2026-12-01', 'version_number' => 1, 'is_active' => 1],
            ['id' => 22, 'cartera_id' => 2, 'periodo' => '2027-01-01', 'version_number' => 1, 'is_active' => 1],
            ['id' => 23, 'cartera_id' => 3, 'periodo' => '2027-01-01', 'version_number' => 1, 'is_active' => 1],
        ]);

        // Documento compartido '70001122': solo KP INVEST en 2026-11, solo TEC CENTER en 2026-12, AMBAS en 2027-01
        $src->table('asignaciones')->insert([
            [
                'id' => 70, 'cartera_id' => 2, 'version_id' => 20, 'periodo' => '2026-11-01',
                'codigo' => 'KP-01', 'documento' => '70001122', 'nombre_cliente' => 'COMPARTIDO TEST',
                'entidad' => 'BANCO A', 'deuda_capital' => 1000, 'deuda_total' => 1200, 'estado_pago' => 'PENDIENTE',
            ],
            [
                'id' => 71, 'cartera_id' => 3, 'version_id' => 21, 'periodo' => '2026-12-01',
                'codigo' => 'TC-01', 'documento' => '70001122', 'nombre_cliente' => 'COMPARTIDO TEST',
                'entidad' => 'BANCO B', 'deuda_capital' => 800, 'deuda_total' => 950, 'estado_pago' => 'PENDIENTE',
            ],
            [
                'id' => 72, 'cartera_id' => 2, 'version_id' => 22, 'periodo' => '2027-01-01',
                'codigo' => 'KP-02', 'documento' => '70001122', 'nombre_cliente' => 'COMPARTIDO TEST',
                'entidad' => 'BANCO A', 'deuda_capital' => 1000, 'deuda_total' => 1200, 'estado_pago' => 'PENDIENTE',
            ],
            [
                'id' => 73, 'cartera_id' => 3, 'version_id' => 23, 'periodo' => '2027-01-01',
                'codigo' => 'TC-02', 'documento' => '70001122', 'nombre_cliente' => 'COMPARTIDO TEST',
                'entidad' => 'BANCO B', 'deuda_capital' => 800, 'deuda_total' => 950, 'estado_pago' => 'PENDIENTE',
            ],
        ]);

        // Gestiones de prueba:
        // 301: campaña técnica MULTI_DICIEMBRE_2026 en cliente exclusivo '00412345' (EXPERTIS) -> debe resolverse a EXPERTIS
        // 302: cartera contradictoria 'KP INVEST' en cliente exclusivo '00412345' (EXPERTIS) -> debe rechazarse (CONTRADICTORY_PORTFOLIO)
        // 303: campaña MULTICARTERA en compartido '70001122' mes 2026-11 -> debe resolverse a KP INVEST
        // 304: campaña MULTI en compartido '70001122' mes 2026-12 -> debe resolverse a TEC CENTER
        // 305: campaña MULTI en compartido '70001122' mes 2027-01 (ambas activas) -> debe rechazarse (AMBIGUOUS_SHARED_PORTFOLIO)
        // 306: cliente histórico sin asignaciones '00889900' con cartera explícita 'EXPERTIS' y tipificación oficial 'PROMESA DE PAGO' -> crea cliente histórico sin cuentas
        // 307: cliente sin asignaciones '00889901' con campaña técnica 'MULTICARTERA' -> rechazado (UNMAPPED_PORTFOLIO_NO_ASSIGNMENT)
        $src->table('gestiones_sp')->insert([
            [
                'id' => 301, 'fecha_gestion' => '2026-12-07 14:00:00', 'documento' => '00412345',
                'telefono' => '999888777', 'status' => 'CONTACTO DIRECTO', 'tipificacion' => 'TITULAR SOLICITA VOLVER A LLAMAR',
                'observacion' => 'Campaña técnica exclusivo', 'fecha_pago' => null, 'monto_pago' => null,
                'nombre' => 'TITULAR CEROS', 'cartera' => 'MULTI_DICIEMBRE_2026',
            ],
            [
                'id' => 302, 'fecha_gestion' => '2026-12-07 14:05:00', 'documento' => '00412345',
                'telefono' => '999888777', 'status' => 'CONTACTO DIRECTO', 'tipificacion' => 'NO CONTESTA',
                'observacion' => 'Cartera contradictoria', 'fecha_pago' => null, 'monto_pago' => null,
                'nombre' => 'TITULAR CEROS', 'cartera' => 'KP INVEST',
            ],
            [
                'id' => 303, 'fecha_gestion' => '2026-11-15 10:00:00', 'documento' => '70001122',
                'telefono' => '988776655', 'status' => 'CONTACTO DIRECTO', 'tipificacion' => 'NOC',
                'observacion' => 'Mes exclusivo KP', 'fecha_pago' => null, 'monto_pago' => null,
                'nombre' => 'COMPARTIDO TEST', 'cartera' => 'MULTICARTERA',
            ],
            [
                'id' => 304, 'fecha_gestion' => '2026-12-15 10:00:00', 'documento' => '70001122',
                'telefono' => '988776655', 'status' => 'CONTACTO DIRECTO', 'tipificacion' => 'VLL',
                'observacion' => 'Mes exclusivo TEC', 'fecha_pago' => null, 'monto_pago' => null,
                'nombre' => 'COMPARTIDO TEST', 'cartera' => 'MULTI',
            ],
            [
                'id' => 305, 'fecha_gestion' => '2027-01-10 10:00:00', 'documento' => '70001122',
                'telefono' => '988776655', 'status' => 'CONTACTO DIRECTO', 'tipificacion' => 'VLL',
                'observacion' => 'Mes ambiguo KP+TEC', 'fecha_pago' => null, 'monto_pago' => null,
                'nombre' => 'COMPARTIDO TEST', 'cartera' => 'MULTI',
            ],
            [
                'id' => 306, 'fecha_gestion' => '2026-12-07 15:00:00', 'documento' => '00889900',
                'telefono' => '911223344', 'status' => 'CONTACTO DIRECTO', 'tipificacion' => 'PROMESA DE PAGO',
                'observacion' => 'Solo en gestiones_sp', 'fecha_pago' => '2026-12-20', 'monto_pago' => 350.00,
                'nombre' => 'CLIENTE HISTORICO SOLO GESTION', 'cartera' => 'EXPERTIS',
            ],
            [
                'id' => 307, 'fecha_gestion' => '2026-12-07 15:10:00', 'documento' => '00889901',
                'telefono' => '911223345', 'status' => 'NO CONTACTO', 'tipificacion' => 'NO CONTESTA',
                'observacion' => 'Sin asignacion y multicartera', 'fecha_pago' => null, 'monto_pago' => null,
                'nombre' => 'SIN CARTERA DETERMINABLE', 'cartera' => 'MULTICARTERA',
            ],
        ]);

        // Importar clientes y luego gestiones (y probar reprocesamiento idempotente con --reset-cursor)
        $this->artisan('escall:import-production', ['--only' => 'all', '--batch' => 100])->assertExitCode(0);
        $this->artisan('escall:import-production', ['--only' => 'interactions', '--batch' => 100, '--reset-cursor' => true])->assertExitCode(0);

        $expertisId = (int) DB::table('portfolios')->where('name', 'EXPERTIS')->value('id');
        $kpId = (int) DB::table('portfolios')->where('name', 'KP INVEST')->value('id');
        $tecId = (int) DB::table('portfolios')->where('name', 'TEC CENTER')->value('id');

        // 301: campaña técnica conservada en portfolio_code_raw y resuelta a EXPERTIS
        $i301 = DB::table('interactions')->where('source_fingerprint', hash('sha256', 'escarperu_production:gestiones_sp:301'))->first();
        $this->assertNotNull($i301);
        $this->assertSame($expertisId, (int) $i301->portfolio_id);
        $this->assertSame('MULTI_DICIEMBRE_2026', $i301->portfolio_code_raw);

        // 302: cartera contradictoria rechazada
        $this->assertNull(DB::table('interactions')->where('source_fingerprint', hash('sha256', 'escarperu_production:gestiones_sp:302'))->first());
        $this->assertDatabaseHas('production_import_rejections', ['source_id' => '302', 'reason_code' => 'CONTRADICTORY_PORTFOLIO']);

        // 303 -> KP INVEST, 304 -> TEC CENTER, 305 -> AMBIGUOUS_SHARED_PORTFOLIO
        $i303 = DB::table('interactions')->where('source_fingerprint', hash('sha256', 'escarperu_production:gestiones_sp:303'))->first();
        $i304 = DB::table('interactions')->where('source_fingerprint', hash('sha256', 'escarperu_production:gestiones_sp:304'))->first();
        $this->assertSame($kpId, (int) $i303->portfolio_id);
        $this->assertSame('MULTICARTERA', $i303->portfolio_code_raw);
        $this->assertSame($tecId, (int) $i304->portfolio_id);
        $this->assertNull(DB::table('interactions')->where('source_fingerprint', hash('sha256', 'escarperu_production:gestiones_sp:305'))->first());
        $this->assertDatabaseHas('production_import_rejections', ['source_id' => '305', 'reason_code' => 'AMBIGUOUS_SHARED_PORTFOLIO']);

        // 306 -> cliente histórico creado sin cuentas ni asignaciones inventadas
        $histClient = DB::table('clients')->where('document_number', '00889900')->first();
        $this->assertNotNull($histClient);
        $this->assertSame(0, (int) $histClient->is_demo);
        $this->assertSame(0, DB::table('client_accounts')->where('client_id', $histClient->id)->count());
        $i306 = DB::table('interactions')->where('source_fingerprint', hash('sha256', 'escarperu_production:gestiones_sp:306'))->first();
        $this->assertNotNull($i306);
        $this->assertSame((int) $histClient->id, (int) $i306->client_id);

        // 307 -> rechazado sin cartera ni asignación
        $this->assertDatabaseHas('production_import_rejections', ['source_id' => '307', 'reason_code' => 'UNMAPPED_PORTFOLIO_NO_ASSIGNMENT']);
    }
}
