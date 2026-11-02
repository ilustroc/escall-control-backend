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
        Schema::create('interactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sync_run_id')->nullable()->constrained('sync_runs')->nullOnDelete();
            $table->string('source_fingerprint', 64)->unique()->comment('Huella hash SHA-256 para idempotencia deduplicada');
            $table->dateTime('managed_at')->index()->comment('Fecha y hora de la gestión (zona America/Lima)');
            $table->foreignId('client_id')->nullable()->constrained('clients')->nullOnDelete();
            $table->foreignId('advisor_id')->constrained('advisors');
            $table->foreignId('portfolio_id')->constrained('portfolios');
            $table->foreignId('contact_result_id')->constrained('contact_results');
            $table->string('document_number', 20)->index()->comment('DNI o RUC del titular');
            $table->string('phone', 30)->nullable();
            $table->string('channel', 50)->default('call');
            $table->unsignedInteger('duration_seconds')->default(0);
            $table->text('observation')->nullable();
            
            // Valores crudos conservados para auditoría
            $table->string('contact_type_raw', 100)->nullable();
            $table->string('result_type_raw', 150)->nullable();
            $table->date('commitment_date_raw')->nullable()->comment('Fecha de pago comprometida extraída del SP');
            $table->decimal('commitment_amount_raw', 14, 2)->nullable()->comment('Monto de compromiso extraído del SP');
            $table->string('advisor_name_raw', 150)->nullable();
            $table->string('portfolio_code_raw', 100)->nullable();
            
            $table->string('source_system', 50)->default('ESCALL.sp_gestiones');
            $table->boolean('is_valid')->default(true);
            $table->timestamps();

            // Índices compuestos para alto rendimiento en analítica operativa y aislamiento
            $table->index(['managed_at', 'portfolio_id', 'advisor_id'], 'idx_interactions_analytics');
            $table->index(['document_number', 'managed_at'], 'idx_interactions_doc_date');
            $table->index(['advisor_id', 'managed_at'], 'idx_interactions_adv_date');
            $table->index(['contact_result_id', 'managed_at'], 'idx_interactions_result_date');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('interactions');
    }
};
