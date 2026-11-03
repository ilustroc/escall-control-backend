<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            if (!Schema::hasColumn('payments', 'is_demo')) {
                $table->boolean('is_demo')->default(false)->after('reconciled')->index();
            }
        });

        Schema::table('operational_alerts', function (Blueprint $table) {
            if (!Schema::hasColumn('operational_alerts', 'is_demo')) {
                $table->boolean('is_demo')->default(false)->after('is_acknowledged')->index();
            }
        });

        // Marcar pagos de clientes demo como demo
        $demoClientIds = DB::table('clients')->where('is_demo', true)->pluck('id');
        if ($demoClientIds->isNotEmpty()) {
            DB::table('payments')->whereIn('client_id', $demoClientIds)->update(['is_demo' => true]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('operational_alerts', function (Blueprint $table) {
            if (Schema::hasColumn('operational_alerts', 'is_demo')) {
                $table->dropColumn('is_demo');
            }
        });

        Schema::table('payments', function (Blueprint $table) {
            if (Schema::hasColumn('payments', 'is_demo')) {
                $table->dropColumn('is_demo');
            }
        });
    }
};
