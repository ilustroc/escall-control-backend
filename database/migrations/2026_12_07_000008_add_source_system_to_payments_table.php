<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payments')) {
            Schema::table('payments', function (Blueprint $table) {
                if (! Schema::hasColumn('payments', 'source_system')) {
                    $table->string('source_system', 32)->default('manual')->index('idx_payments_source_system');
                }
                if (! Schema::hasColumn('payments', 'simulation_key')) {
                    $table->string('simulation_key', 80)->nullable()->unique('uq_payments_simulation_key');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('payments')) {
            Schema::table('payments', function (Blueprint $table) {
                if (Schema::hasColumn('payments', 'simulation_key')) {
                    $table->dropUnique('uq_payments_simulation_key');
                    $table->dropColumn('simulation_key');
                }
                if (Schema::hasColumn('payments', 'source_system')) {
                    $table->dropIndex('idx_payments_source_system');
                    $table->dropColumn('source_system');
                }
            });
        }
    }
};
