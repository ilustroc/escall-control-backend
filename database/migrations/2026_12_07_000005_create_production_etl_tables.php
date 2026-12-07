<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('production_import_runs')) {
            Schema::create('production_import_runs', function (Blueprint $table) {
                $table->id();
                $table->string('scope', 32)->default('all'); // clients | interactions | all
                $table->boolean('is_dry_run')->default(false);
                $table->string('status', 32)->default('running'); // running | completed | failed
                $table->string('source_database', 100)->nullable();
                $table->string('source_user', 120)->nullable();
                $table->string('target_database', 100)->nullable();
                $table->string('target_user', 120)->nullable();
                $table->unsignedInteger('batch_size')->default(1000);
                $table->unsignedBigInteger('read_count')->default(0);
                $table->unsignedBigInteger('inserted_count')->default(0);
                $table->unsignedBigInteger('updated_count')->default(0);
                $table->unsignedBigInteger('skipped_count')->default(0);
                $table->unsignedBigInteger('rejected_count')->default(0);
                $table->json('parity_summary')->nullable();
                $table->string('error_summary', 500)->nullable();
                $table->unsignedInteger('duration_ms')->nullable();
                $table->dateTime('started_at');
                $table->dateTime('finished_at')->nullable();
                $table->timestamps();

                $table->index(['scope', 'status', 'created_at'], 'idx_prod_imp_runs_scope_status');
            });
        }

        if (! Schema::hasTable('production_import_cursors')) {
            Schema::create('production_import_cursors', function (Blueprint $table) {
                $table->id();
                $table->string('cursor_key', 64)->unique();
                $table->unsignedBigInteger('last_source_id')->default(0);
                $table->foreignId('last_run_id')->nullable()->constrained('production_import_runs')->nullOnDelete();
                $table->unsignedBigInteger('total_processed')->default(0);
                $table->dateTime('last_cutoff_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('production_import_rejections')) {
            Schema::create('production_import_rejections', function (Blueprint $table) {
                $table->id();
                $table->foreignId('run_id')->constrained('production_import_runs')->cascadeOnDelete();
                $table->string('entity_type', 40); // asignacion | gestion | promesa
                $table->string('source_id', 64)->nullable()->comment('Identificador técnico de origen, sin PII');
                $table->string('reason_code', 64);
                $table->string('reason_detail', 255)->nullable()->comment('Detalle técnico sanitizado, sin PII');
                $table->timestamp('created_at')->useCurrent();

                $table->index(['run_id', 'entity_type', 'reason_code'], 'idx_prod_imp_rej_run_type');
            });
        }

        // Permitir advisor_id NULL en interactions y payment_promises cuando el origen productivo no incluye asesor
        // (evita inventar asesores ficticios y preserva la integridad referencial).
        if (Schema::hasTable('interactions')) {
            Schema::table('interactions', function (Blueprint $table) {
                $table->unsignedBigInteger('advisor_id')->nullable()->change();
            });
        }

        if (Schema::hasTable('payment_promises')) {
            Schema::table('payment_promises', function (Blueprint $table) {
                $table->unsignedBigInteger('advisor_id')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('production_import_rejections');
        Schema::dropIfExists('production_import_cursors');
        Schema::dropIfExists('production_import_runs');
    }
};
