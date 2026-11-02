<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DatabaseMigrationAndSchemaTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Verifica que todas las tablas requeridas por la especificación de ESCALL Control
     * se creen correctamente mediante las migraciones.
     */
    public function test_all_tables_are_created_via_migrations(): void
    {
        $expectedTables = [
            'roles',
            'advisors',
            'advisor_aliases',
            'users',
            'entities',
            'portfolios',
            'portfolio_aliases',
            'assignment_periods',
            'clients',
            'client_accounts',
            'assignments',
            'contact_groups',
            'contact_results',
            'contact_result_aliases',
            'sync_cursors',
            'sync_runs',
            'staging_interactions',
            'interactions',
            'payment_promises',
            'file_imports',
            'file_import_observations',
            'payments',
            'payment_reconciliations',
            'operational_alerts',
            'system_parameters',
            'audit_logs',
        ];

        foreach ($expectedTables as $table) {
            $this->assertTrue(
                Schema::hasTable($table),
                "La tabla '{$table}' debe existir tras ejecutar las migraciones."
            );
        }
    }

    /**
     * Verifica columnas clave en la tabla interactions.
     */
    public function test_interactions_table_has_expected_columns(): void
    {
        $expectedColumns = [
            'id',
            'sync_run_id',
            'source_fingerprint',
            'managed_at',
            'client_id',
            'advisor_id',
            'portfolio_id',
            'contact_result_id',
            'document_number',
            'phone',
            'channel',
            'duration_seconds',
            'observation',
            'contact_type_raw',
            'result_type_raw',
            'commitment_date_raw',
            'commitment_amount_raw',
            'advisor_name_raw',
            'portfolio_code_raw',
            'source_system',
            'is_valid',
            'created_at',
            'updated_at',
        ];

        foreach ($expectedColumns as $col) {
            $this->assertTrue(
                Schema::hasColumn('interactions', $col),
                "La columna '{$col}' debe existir en 'interactions'."
            );
        }
    }

    /**
     * Verifica columnas en la tabla payment_promises.
     */
    public function test_payment_promises_table_has_expected_columns(): void
    {
        $expectedColumns = [
            'id',
            'interaction_id',
            'client_id',
            'advisor_id',
            'portfolio_id',
            'promise_date',
            'amount',
            'status',
            'fulfilled_at',
            'fulfilled_amount',
            'notes',
        ];

        foreach ($expectedColumns as $col) {
            $this->assertTrue(
                Schema::hasColumn('payment_promises', $col),
                "La columna '{$col}' debe existir en 'payment_promises'."
            );
        }
    }
}
