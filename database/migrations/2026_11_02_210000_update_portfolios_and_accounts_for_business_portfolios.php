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
        Schema::table('portfolios', function (Blueprint $table) {
            if (!Schema::hasColumn('portfolios', 'type')) {
                $table->string('type', 30)->default('internal')->after('name')->index();
            }
            if (!Schema::hasColumn('portfolios', 'internal_portfolio_id')) {
                $table->foreignId('internal_portfolio_id')->nullable()->after('type')->constrained('portfolios')->nullOnDelete();
            }
        });

        // Modificar entity_id para que sea nullable en portfolios (MySQL)
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE portfolios MODIFY entity_id BIGINT UNSIGNED NULL');
        }

        // Actualizar tipos de las carteras existentes
        DB::table('portfolios')->whereIn('code', [
            'EXPERTIS_OCTUBRE_2026',
            'MULTI_AGOSTO_2026',
            'MULTI_OCTUBRE_2026',
            'MULTICARTERA_JULIO_2026',
        ])->update(['type' => 'crm_source']);

        DB::table('portfolios')->whereIn('code', [
            'CARTERA_A',
            'CARTERA_B',
            'CARTERA_C',
        ])->update(['type' => 'internal']);

        // Registrar o habilitar carteras reales del negocio: TEC CENTER y KP INVEST
        $now = now();
        $defaultEntityId = DB::table('entities')->value('id');
        if (!$defaultEntityId) {
            $defaultEntityId = DB::table('entities')->insertGetId([
                'code' => 'ENT_GENERAL',
                'name' => 'ENTIDAD FINANCIERA GENERAL',
                'active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $tecExists = DB::table('portfolios')->where('code', 'TEC_CENTER')->orWhere('name', 'TEC CENTER')->first();
        if (!$tecExists) {
            DB::table('portfolios')->insert([
                'entity_id' => $defaultEntityId,
                'code' => 'TEC_CENTER',
                'name' => 'TEC CENTER',
                'description' => 'Cartera comercial operativa TEC CENTER',
                'type' => 'internal',
                'internal_portfolio_id' => null,
                'active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } else {
            DB::table('portfolios')->where('id', $tecExists->id)->update([
                'type' => 'internal',
                'active' => true,
            ]);
        }

        $kpExists = DB::table('portfolios')->where('code', 'KP_INVEST')->orWhere('name', 'KP INVEST')->first();
        if (!$kpExists) {
            DB::table('portfolios')->insert([
                'entity_id' => $defaultEntityId,
                'code' => 'KP_INVEST',
                'name' => 'KP INVEST',
                'description' => 'Cartera comercial operativa KP INVEST',
                'type' => 'internal',
                'internal_portfolio_id' => null,
                'active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } else {
            DB::table('portfolios')->where('id', $kpExists->id)->update([
                'type' => 'internal',
                'active' => true,
            ]);
        }

        // Agregar entity_id y entity_name_raw a client_accounts
        Schema::table('client_accounts', function (Blueprint $table) {
            if (!Schema::hasColumn('client_accounts', 'entity_id')) {
                $table->foreignId('entity_id')->nullable()->after('portfolio_id')->constrained('entities')->nullOnDelete();
            }
            if (!Schema::hasColumn('client_accounts', 'entity_name_raw')) {
                $table->string('entity_name_raw', 100)->nullable()->after('entity_id');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('client_accounts', function (Blueprint $table) {
            if (Schema::hasColumn('client_accounts', 'entity_id')) {
                $table->dropForeign(['entity_id']);
                $table->dropColumn('entity_id');
            }
            if (Schema::hasColumn('client_accounts', 'entity_name_raw')) {
                $table->dropColumn('entity_name_raw');
            }
        });

        Schema::table('portfolios', function (Blueprint $table) {
            if (Schema::hasColumn('portfolios', 'internal_portfolio_id')) {
                $table->dropForeign(['internal_portfolio_id']);
                $table->dropColumn('internal_portfolio_id');
            }
            if (Schema::hasColumn('portfolios', 'type')) {
                $table->dropColumn('type');
            }
        });
    }
};
