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
        Schema::table('clients', function (Blueprint $table) {
            $table->boolean('is_demo')->default(false)->after('department')->index();
        });

        Schema::table('client_accounts', function (Blueprint $table) {
            $table->boolean('is_demo')->default(false)->after('status')->index();
        });

        Schema::table('assignments', function (Blueprint $table) {
            $table->boolean('is_demo')->default(false)->after('status')->index();
        });

        Schema::table('interactions', function (Blueprint $table) {
            $table->boolean('is_demo')->default(false)->after('is_valid')->index();
        });

        Schema::table('payment_promises', function (Blueprint $table) {
            $table->boolean('is_demo')->default(false)->after('status')->index();
        });

        // Marcar los 5 clientes, cuentas, asignaciones, gestiones y promesas demo
        $seedDnis = ['45892104', '71239845', '10293847', '08765432', '42981023'];
        DB::table('clients')->whereIn('document_number', $seedDnis)->update(['is_demo' => true]);

        $demoClientIds = DB::table('clients')->where('is_demo', true)->pluck('id');
        DB::table('client_accounts')->whereIn('client_id', $demoClientIds)->update(['is_demo' => true]);

        $demoAccountIds = DB::table('client_accounts')->where('is_demo', true)->pluck('id');
        DB::table('assignments')->whereIn('client_account_id', $demoAccountIds)->update(['is_demo' => true]);

        // Las primeras 5 gestiones de prueba
        DB::table('interactions')->whereIn('id', [1, 2, 3, 4, 5])->update(['is_demo' => true]);
        DB::table('payment_promises')->whereIn('interaction_id', [1, 2, 3, 4, 5])->update(['is_demo' => true]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payment_promises', function (Blueprint $table) {
            $table->dropColumn('is_demo');
        });

        Schema::table('interactions', function (Blueprint $table) {
            $table->dropColumn('is_demo');
        });

        Schema::table('assignments', function (Blueprint $table) {
            $table->dropColumn('is_demo');
        });

        Schema::table('client_accounts', function (Blueprint $table) {
            $table->dropColumn('is_demo');
        });

        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn('is_demo');
        });
    }
};
