<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Migración incremental no destructiva para:
     * 1. Permitir descripciones compartidas en contact_results (CAN y PPC = "CANCELACION TOTAL")
     *    manteniendo code como identificador único, agregando weight y official_contact_type.
     * 2. Soportar registro manual de gestiones (created_by_user_id, client_account_id, next_call_at).
     * 3. Etiquetar origen en payments y payment_promises (source_system) para aislar simulaciones.
     */
    public function up(): void
    {
        if (Schema::hasTable('contact_results')) {
            // Eliminar índice UNIQUE sobre contact_results.name de forma segura (MySQL/MariaDB y SQLite)
            $driver = DB::connection()->getDriverName();
            if ($driver === 'sqlite') {
                Schema::table('contact_results', function (Blueprint $table) {
                    try {
                        $table->dropUnique(['name']);
                    } catch (\Throwable) {
                    }
                });
            } else {
                $idx = DB::selectOne("
                    SELECT INDEX_NAME
                    FROM information_schema.STATISTICS
                    WHERE TABLE_SCHEMA = DATABASE()
                      AND TABLE_NAME = 'contact_results'
                      AND COLUMN_NAME = 'name'
                      AND NON_UNIQUE = 0
                    LIMIT 1
                ");
                if ($idx && ! empty($idx->INDEX_NAME)) {
                    Schema::table('contact_results', function (Blueprint $table) use ($idx) {
                        $table->dropUnique($idx->INDEX_NAME);
                    });
                }
            }

            Schema::table('contact_results', function (Blueprint $table) {
                if (! Schema::hasColumn('contact_results', 'weight')) {
                    $table->unsignedTinyInteger('weight')->nullable()->index()->after('name');
                }
                if (! Schema::hasColumn('contact_results', 'official_contact_type')) {
                    $table->string('official_contact_type', 40)->nullable()->after('weight');
                }
            });
        }

        if (Schema::hasTable('interactions')) {
            Schema::table('interactions', function (Blueprint $table) {
                if (! Schema::hasColumn('interactions', 'created_by_user_id')) {
                    $table->foreignId('created_by_user_id')->nullable()->after('advisor_id')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('interactions', 'client_account_id')) {
                    $table->foreignId('client_account_id')->nullable()->after('client_id')->constrained('client_accounts')->nullOnDelete();
                }
                if (! Schema::hasColumn('interactions', 'next_call_at')) {
                    $table->dateTime('next_call_at')->nullable()->after('commitment_amount_raw');
                }
            });
        }

        if (Schema::hasTable('payments') && ! Schema::hasColumn('payments', 'source_system')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->string('source_system', 50)->default('control')->index();
            });
        }

        if (Schema::hasTable('payment_promises') && ! Schema::hasColumn('payment_promises', 'source_system')) {
            Schema::table('payment_promises', function (Blueprint $table) {
                $table->string('source_system', 50)->default('control')->index();
            });
        }
    }

    public function down(): void
    {
        // Migración incremental no destructiva
    }
};
