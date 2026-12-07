<?php

namespace Tests\Feature;

use App\Models\DocumentTemplate;
use App\Models\Role;
use App\Models\User;
use App\Services\DatabaseGuard;
use Database\Seeders\RoleSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class ProductionDeploymentAdaptationTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $advisor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RoleSeeder::class]);

        $adminRole = Role::where('name', Role::ADMIN)->firstOrFail();
        $advisorRole = Role::where('name', Role::ADVISOR)->firstOrFail();

        $this->admin = User::create([
            'name' => 'Admin Producción',
            'email' => 'admin.prod@escallperu.test',
            'password' => Hash::make('StrongProdPass2026!'),
            'role_id' => $adminRole->id,
            'active' => true,
        ]);

        $this->advisor = User::create([
            'name' => 'Asesor Producción',
            'email' => 'asesor.prod@escallperu.test',
            'password' => Hash::make('StrongProdPass2026!'),
            'role_id' => $advisorRole->id,
            'active' => true,
        ]);

        $this->bootIsolatedProductionReadOnlySchema();
    }

    /**
     * Crea un esquema SQLite en memoria aislado que replica exactamente las tablas reales de
     * escarperu_production sin tocar ninguna base productiva.
     */
    protected function bootIsolatedProductionReadOnlySchema(): void
    {
        // 1. Crear tablas en conexión temporal de setup (read_only = false) y luego activar read_only = true
        config([
            'database.connections.prod_test_setup' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'read_only' => false,
            ],
        ]);

        $pdo = DB::connection('prod_test_setup')->getPdo();
        $schema = Schema::connection('prod_test_setup');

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
            $table->unsignedBigInteger('importacion_id')->default(1);
            $table->unsignedBigInteger('version_id');
            $table->date('periodo');
            $table->string('codigo', 150);
            $table->string('documento', 50);
            $table->string('nombre_cliente', 255)->nullable();
            $table->string('entidad', 255)->nullable();
            $table->string('cosecha', 150)->nullable();
            $table->string('sub_cosecha', 150)->nullable();
            $table->date('fecha_compra')->nullable();
            $table->string('tipo_deuda', 150)->nullable();
            $table->string('situacion_judicial', 150)->nullable();
            $table->string('producto', 255)->nullable();
            $table->string('sub_producto', 255)->nullable();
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
        });

        $schema->create('llamadas_intentos', function (Blueprint $table) {
            $table->unsignedBigInteger('id_intento')->primary();
            $table->dateTime('fecha_llamada');
            $table->string('documento', 64)->nullable();
            $table->string('telefono', 64)->nullable();
            $table->string('resultado_telefonico', 128)->nullable();
            $table->string('deteccion_marcador', 128)->nullable();
            $table->string('atencion_asesor', 128)->nullable();
            $table->string('motivo_cierre', 128)->nullable();
            $table->string('asesor', 150)->nullable();
            $table->string('anexo', 64)->nullable();
            $table->unsignedInteger('duracion')->nullable();
            $table->unsignedInteger('segundos_contestada')->nullable();
        });

        $schema->create('sp_ingesta_runs', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->string('process', 40);
            $table->string('trigger_source', 32)->default('scheduler');
            $table->boolean('is_dry_run')->default(false);
            $table->dateTime('period_from')->nullable();
            $table->dateTime('period_to')->nullable();
            $table->unsignedInteger('fetched_count')->default(0);
            $table->unsignedInteger('valid_count')->default(0);
            $table->unsignedInteger('inserted_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->unsignedInteger('unchanged_count')->default(0);
            $table->unsignedInteger('rejected_count')->default(0);
            $table->string('status', 48)->default('completed');
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->string('error_message', 512)->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('finished_at')->nullable();
        });

        $schema->create('sp_ingesta_cursors', function (Blueprint $table) {
            $table->string('cursor_key', 64)->primary();
            $table->unsignedBigInteger('last_id')->default(0);
            $table->unsignedBigInteger('total_rows')->default(0);
            $table->dateTime('last_synced_at')->nullable();
        });

        // Insertar datos sintéticos realistas en la base de prueba aislada
        $setup = DB::connection('prod_test_setup');
        $setup->table('carteras')->insert(['id' => 1, 'nombre' => 'EXPERTIS', 'activo' => 1]);
        $setup->table('cartera_aliases')->insert(['id' => 1, 'origen_cartera' => 'EXPERTIS_CASTIGO', 'cartera_id' => 1]);

        // Versión 1 inactiva (superseded) y Versión 2 activa
        $setup->table('asignacion_versiones')->insert([
            ['id' => 10, 'cartera_id' => 1, 'periodo' => '2026-12-01', 'version_number' => 1, 'is_active' => 0],
            ['id' => 11, 'cartera_id' => 1, 'periodo' => '2026-12-01', 'version_number' => 2, 'is_active' => 1],
        ]);

        // Cliente 40112233 tiene 2 operaciones en la versión activa (id=11) y 1 obsoleta en la versión inactiva (id=10)
        $setup->table('asignaciones')->insert([
            [
                'id' => 1, 'cartera_id' => 1, 'version_id' => 10, 'periodo' => '2026-12-01',
                'codigo' => 'OP-OBSOLETA', 'documento' => '40112233', 'nombre_cliente' => 'TITULAR PRUEBA PROD',
                'entidad' => 'BANCO DEMO', 'producto' => 'PRESTAMO', 'deuda_capital' => 9999, 'deuda_total' => 12000,
                'descuento' => 0, 'estado_pago' => 'SIN_PAGO',
            ],
            [
                'id' => 2, 'cartera_id' => 1, 'version_id' => 11, 'periodo' => '2026-12-01',
                'codigo' => 'OP-1001', 'documento' => '40112233', 'nombre_cliente' => 'TITULAR PRUEBA PROD',
                'entidad' => 'BANCO DEMO', 'producto' => 'TARJETA', 'deuda_capital' => 1000, 'deuda_total' => 1500,
                'descuento' => 200, 'estado_pago' => 'PENDIENTE',
            ],
            [
                'id' => 3, 'cartera_id' => 1, 'version_id' => 11, 'periodo' => '2026-12-01',
                'codigo' => 'OP-1002', 'documento' => '40112233', 'nombre_cliente' => 'TITULAR PRUEBA PROD',
                'entidad' => 'BANCO DEMO', 'producto' => 'PRESTAMO', 'deuda_capital' => 2500, 'deuda_total' => 3100,
                'descuento' => 500, 'estado_pago' => 'PENDIENTE',
            ],
        ]);

        $setup->table('tipificaciones')->insert([
            'id' => 1, 'codigo' => 'PDP', 'descripcion' => 'Promesa de Pago', 'tipo_contacto' => 'CONTACTO EFECTIVO', 'peso' => 1, 'activo' => 1,
        ]);
        $setup->table('tipificaciones_homologaciones')->insert([
            'id' => 1, 'tipificacion_original' => 'PROMESA DE PAGO', 'tipificacion_normalizada' => 'PROMESA DE PAGO', 'tipificacion_id' => 1, 'activo' => 1,
        ]);
        $setup->table('gestiones_sp')->insert([
            'id' => 500, 'fecha_gestion' => '2026-12-07 10:00:00', 'documento' => '40112233', 'telefono' => '999111222',
            'status' => 'CONTACTO DIRECTO', 'tipificacion' => 'PROMESA DE PAGO', 'observacion' => 'Ofrece cancelar cuota',
            'fecha_pago' => '2026-12-10', 'monto_pago' => 500.00, 'nombre' => 'TITULAR PRUEBA PROD', 'cartera' => 'EXPERTIS',
        ]);
        $setup->table('llamadas_intentos')->insert([
            'id_intento' => 9001, 'fecha_llamada' => '2026-12-07 09:55:00', 'documento' => '40112233',
            'telefono' => '999111333', 'resultado_telefonico' => 'CONTESTADA', 'asesor' => 'ASESOR_1',
            'anexo' => '104', 'duracion' => 120, 'segundos_contestada' => 95,
        ]);
        $setup->table('sp_ingesta_runs')->insert([
            'id' => '11111111-1111-1111-1111-111111111111', 'process' => 'gestiones_sp', 'trigger_source' => 'scheduler',
            'is_dry_run' => 0, 'fetched_count' => 120, 'valid_count' => 120, 'inserted_count' => 120,
            'status' => 'completed', 'duration_ms' => 1420, 'started_at' => '2026-12-07 09:00:00', 'finished_at' => '2026-12-07 09:00:02',
        ]);
        $setup->table('sp_ingesta_cursors')->insert([
            'cursor_key' => 'llamadas_intentos', 'last_id' => 9001, 'total_rows' => 1, 'last_synced_at' => '2026-12-07 09:00:02',
        ]);

        // Reutilizar el mismo PDO en la conexión production_readonly marcada read_only = true
        config([
            'database.connections.production_readonly' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'read_only' => true,
            ],
            'escall.data_source' => 'production_readonly',
            'escall.production_readonly_connection' => 'production_readonly',
            'escall.sync_scheduler_enabled' => false,
            'escall.allow_operational_writes' => false,
            'escall.allow_external_pii_transfer' => false,
        ]);
        DB::purge('production_readonly');
        DB::connection('production_readonly')->setPdo($pdo);
        DB::connection('production_readonly')->setReadPdo($pdo);
    }

    public function test_production_readonly_blocks_all_write_and_ddl_statements(): void
    {
        $mutatingStatements = [
            'INSERT INTO carteras (nombre, activo) VALUES ("HACK", 1)',
            'UPDATE carteras SET activo = 0 WHERE id = 1',
            'DELETE FROM carteras WHERE id = 1',
            'DROP TABLE carteras',
            'ALTER TABLE carteras ADD COLUMN x INT',
            'SELECT * FROM carteras; DELETE FROM carteras',
            'SELECT * FROM carteras FOR UPDATE',
        ];

        foreach ($mutatingStatements as $sql) {
            try {
                DatabaseGuard::assertReadOnlyQuery($sql, 'production_readonly');
                $this->fail("Se esperaba que DatabaseGuard bloqueara: {$sql}");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('DatabaseGuard', $e->getMessage());
            }
        }

        // Verificar que la ejecución real a través de DB::connection('production_readonly') también bloquea INSERT
        $this->expectException(RuntimeException::class);
        DB::connection('production_readonly')->table('carteras')->insert(['nombre' => 'BLOQUEADO', 'activo' => 1]);
    }

    public function test_active_versions_and_multiple_operations_per_client_are_resolved_accurately(): void
    {
        // Listar clientes: debe consolidar OP-1001 + OP-1002 y excluir OP-OBSOLETA (version_id=10 inactiva)
        $list = $this->actingAs($this->admin, 'sanctum')->getJson('/api/clients');
        $list->assertOk()
            ->assertJsonPath('meta.source', 'production_readonly')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.documentNumber', '40112233')
            ->assertJsonPath('data.0.operationsCount', 2)
            ->assertJsonPath('data.0.totalCapital', 3500)
            ->assertJsonPath('data.0.totalDebt', 4600);

        // Detalle 360°: múltiples operaciones, teléfonos de gestiones + llamadas, gestiones homologadas e intentos
        $detail = $this->actingAs($this->admin, 'sanctum')->getJson('/api/clients/40112233');
        $detail->assertOk()
            ->assertJsonPath('data.operationsCount', 2)
            ->assertJsonCount(2, 'data.accounts')
            ->assertJsonCount(2, 'data.phones')
            ->assertJsonCount(1, 'data.interactions')
            ->assertJsonCount(1, 'data.callAttempts')
            ->assertJsonPath('data.interactions.0.codigoHomologado', 'PDP')
            ->assertJsonPath('data.notes.advisorAssignmentAvailable', false)
            ->assertJsonPath('data.notes.paymentsTableAvailable', false);
    }

    public function test_advisor_is_strictly_blocked_in_production_readonly_without_valid_assignment(): void
    {
        $this->actingAs($this->advisor, 'sanctum')
            ->getJson('/api/clients')
            ->assertStatus(403);

        $this->actingAs($this->advisor, 'sanctum')
            ->getJson('/api/clients/40112233')
            ->assertStatus(403);

        $this->actingAs($this->advisor, 'sanctum')
            ->getJson('/api/interactions')
            ->assertStatus(403);
    }

    public function test_catalogs_and_sync_history_read_from_production_readonly_and_duplicate_sync_is_disabled(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/catalogs/carteras')
            ->assertOk()
            ->assertJsonPath('meta.source', 'production_readonly')
            ->assertJsonPath('data.0.name', 'EXPERTIS');

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/catalogs/tipificaciones')
            ->assertOk()
            ->assertJsonPath('meta.source', 'production_readonly')
            ->assertJsonPath('data.0.results.0.code', 'PDP');

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/sync/status')
            ->assertOk()
            ->assertJsonPath('data.managedExternally', true)
            ->assertJsonPath('data.syncSchedulerEnabled', false);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/sync/runs')
            ->assertOk()
            ->assertJsonPath('meta.source', 'production_readonly')
            ->assertJsonPath('data.0.process', 'gestiones_sp');

        // Reintento manual SP bloqueado para no duplicar sincronización
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/sync/retry')
            ->assertStatus(403);

        // Verificar que el scheduler no registra escall:sync-gestiones cuando está deshabilitado
        $schedule = app(Schedule::class);
        $hasSyncEvent = collect($schedule->events())
            ->contains(fn ($event) => str_contains((string) $event->command, 'escall:sync-gestiones'));
        $this->assertFalse($hasSyncEvent);
    }

    public function test_operational_writes_and_external_pii_pdf_transfer_are_blocked_in_production_readonly(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/imports/assignments', ['period' => '202612', 'content' => 'a,b'])
            ->assertStatus(403);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/imports/payments', ['period' => '202612', 'content' => 'a,b'])
            ->assertStatus(403);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/payments/reconcile', ['payment_id' => 1, 'payment_promise_id' => 1])
            ->assertStatus(403);

        $tpl = DocumentTemplate::create([
            'code' => 'TPL-PROD-01',
            'name' => 'Carta Prueba',
            'document_type' => 'Carta',
            'current_version' => '1.0',
            'file_name' => 'carta.docx',
            'storage_path' => 'templates/carta.docx',
            'active' => true,
        ]);

        // Envío de PDF con datos de clientes a iLovePDF bloqueado hasta autorización expresa
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/documents/generate', [
                'templateId' => $tpl->id,
                'format' => 'PDF',
            ])
            ->assertStatus(403);
    }

    public function test_accidental_migrations_and_seeders_against_production_are_blocked(): void
    {
        $this->expectException(RuntimeException::class);
        DatabaseGuard::assertMigrationAllowed('migrate', 'production_readonly');
    }

    public function test_accidental_migration_against_blocked_database_name_is_rejected(): void
    {
        config(['database.connections.mysql.database' => 'escarperu_production']);
        $this->expectException(RuntimeException::class);
        DatabaseGuard::assertMigrationAllowed('migrate:fresh', 'mysql');
    }

    public function test_deployment_artifacts_and_mysql_mariadb_compatibility(): void
    {
        $grantsSql = file_get_contents(base_path('deploy/cpanel/mysql_production_readonly_grants.sql'));
        $this->assertNotFalse($grantsSql);
        $this->assertStringContainsString('GRANT SELECT ON `escarperu_production`.`asignaciones`', $grantsSql);
        $this->assertStringNotContainsString('GRANT INSERT', $grantsSql);
        $this->assertStringNotContainsString('GRANT UPDATE', $grantsSql);
        $this->assertStringNotContainsString('GRANT DELETE', $grantsSql);
        $this->assertStringNotContainsString('GRANT ALL', $grantsSql);

        $frontController = file_get_contents(base_path('deploy/cpanel/public_html_api_index.php'));
        $this->assertNotFalse($frontController);
        $this->assertStringContainsString('/home/escarperu/apps/escall-control/backend', $frontController);

        // Verificar compatibilidad utf8mb4 / strict en config/database.php original
        $dbConfig = require base_path('config/database.php');
        $this->assertSame('utf8mb4', $dbConfig['connections']['production_readonly']['charset']);
        $this->assertSame('utf8mb4_unicode_ci', $dbConfig['connections']['production_readonly']['collation']);
        $this->assertTrue($dbConfig['connections']['production_readonly']['strict']);
        $this->assertTrue($dbConfig['connections']['production_readonly']['read_only']);
    }
}
