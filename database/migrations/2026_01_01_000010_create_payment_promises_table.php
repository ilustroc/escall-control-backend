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
        Schema::create('payment_promises', function (Blueprint $table) {
            $table->id();
            $table->foreignId('interaction_id')->unique()->constrained('interactions')->cascadeOnDelete()->comment('Gestión de origen de donde deriva la promesa');
            $table->foreignId('client_id')->nullable()->constrained('clients')->nullOnDelete();
            $table->foreignId('advisor_id')->constrained('advisors');
            $table->foreignId('portfolio_id')->constrained('portfolios');
            $table->date('promise_date')->index()->comment('Fecha pactada de pago');
            $table->decimal('amount', 14, 2)->comment('Monto pactado');
            $table->string('status', 30)->default('pendiente')->comment('pendiente, vence_hoy, vencida, cumplida, parcialmente_cumplida, anulada');
            $table->dateTime('fulfilled_at')->nullable()->comment('Fecha-hora en que se concibió el pago que cumple la promesa');
            $table->decimal('fulfilled_amount', 14, 2)->nullable()->comment('Monto real pagado conciliado');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['promise_date', 'status'], 'idx_pdp_date_status');
            $table->index(['advisor_id', 'status'], 'idx_pdp_advisor_status');
            $table->index(['portfolio_id', 'status'], 'idx_pdp_portfolio_status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payment_promises');
    }
};
