<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations on escall_control.
     */
    public function up(): void
    {
        Schema::create('sync_cursors', function (Blueprint $table) {
            $table->id();
            $table->string('source_name', 50)->unique()->comment('Identificador de la fuente, p.ej. sp_gestiones');
            $table->dateTime('last_successful_cursor')->nullable()->comment('Última fecha-hora extraída y consolidada correctamente');
            $table->dateTime('last_run_at')->nullable()->comment('Fecha-hora de la última ejecución');
            $table->dateTime('next_run_at')->nullable()->comment('Fecha-hora estimada de próxima ejecución');
            $table->string('status', 30)->default('idle')->comment('idle, running, success, warning, failed');
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->json('meta')->nullable()->comment('Parámetros de ventana, solapamiento y configuración');
            $table->timestamps();
        });

        Schema::create('sync_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sync_cursor_id')->constrained('sync_cursors')->cascadeOnDelete();
            $table->dateTime('source_min_at')->comment('Límite inferior de la ventana consultada');
            $table->dateTime('source_max_at')->comment('Límite superior de la ventana consultada');
            $table->dateTime('started_at');
            $table->dateTime('finished_at')->nullable();
            $table->unsignedInteger('fetched_count')->default(0)->comment('Registros devueltos por el SP');
            $table->unsignedInteger('valid_count')->default(0)->comment('Registros válidos');
            $table->unsignedInteger('observed_count')->default(0)->comment('Registros con advertencias o no homologables');
            $table->unsignedInteger('inserted_count')->default(0)->comment('Nuevos registros consolidados');
            $table->unsignedInteger('duplicate_count')->default(0)->comment('Registros ignorados por duplicidad');
            $table->string('status', 30)->default('running')->comment('running, success, partial, failed');
            $table->text('error_summary')->nullable();
            $table->string('trigger', 30)->default('scheduled')->comment('scheduled, manual, retry');
            $table->timestamps();

            $table->index(['status', 'started_at']);
        });

        Schema::create('staging_interactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sync_run_id')->nullable()->constrained('sync_runs')->nullOnDelete();
            $table->string('managed_at_raw', 50)->nullable();
            $table->string('document_number_raw', 50)->nullable();
            $table->string('phone_raw', 50)->nullable();
            $table->string('contact_type_raw', 100)->nullable();
            $table->string('result_type_raw', 150)->nullable();
            $table->text('observation_raw')->nullable();
            $table->string('commitment_date_raw', 50)->nullable();
            $table->string('commitment_amount_raw', 50)->nullable();
            $table->string('advisor_name_raw', 150)->nullable();
            $table->string('portfolio_code_raw', 100)->nullable();
            $table->json('raw_payload')->nullable();
            $table->string('source_fingerprint', 64)->nullable()->index();
            $table->string('status', 30)->default('pending')->comment('pending, processed, observed, duplicate, rejected');
            $table->json('validation_errors')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('staging_interactions');
        Schema::dropIfExists('sync_runs');
        Schema::dropIfExists('sync_cursors');
    }
};
