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
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('file_import_id')->nullable()->constrained('file_imports')->nullOnDelete();
            $table->foreignId('client_id')->nullable()->constrained('clients')->nullOnDelete();
            $table->foreignId('portfolio_id')->nullable()->constrained('portfolios')->nullOnDelete();
            $table->foreignId('advisor_id')->nullable()->constrained('advisors')->nullOnDelete();
            $table->foreignId('client_account_id')->nullable()->constrained('client_accounts')->nullOnDelete();
            
            $table->string('account_code_raw', 60)->nullable()->comment('CODIGO recibido en el archivo de pagos');
            $table->date('payment_date')->index()->comment('Fecha de pago real confirmada en extracto/archivo');
            $table->decimal('amount', 14, 2)->comment('Monto pagado efectivamente');
            $table->string('channel', 50)->nullable()->comment('Ventanilla, transferencia, agente, etc.');
            $table->string('operation_number', 100)->nullable()->index()->comment('Número de operación bancaria');
            $table->string('raw_operation_type', 50)->nullable()->comment('PAR, PPC u otro valor de origen');
            $table->string('advisor_name_raw', 150)->nullable();
            
            $table->string('reconciliation_status', 30)->default('unmatched')->comment('unmatched, matched, ambiguous');
            $table->boolean('reconciled')->default(false);
            $table->timestamps();

            $table->index(['portfolio_id', 'payment_date'], 'idx_payments_port_date');
            $table->index(['advisor_id', 'payment_date'], 'idx_payments_adv_date');
            $table->index(['reconciliation_status', 'payment_date'], 'idx_payments_rec_date');
        });

        Schema::create('payment_reconciliations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained('payments')->cascadeOnDelete();
            $table->foreignId('payment_promise_id')->nullable()->constrained('payment_promises')->nullOnDelete();
            $table->foreignId('reconciled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('reconciled_amount', 14, 2);
            $table->dateTime('reconciled_at');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['payment_id', 'payment_promise_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payment_reconciliations');
        Schema::dropIfExists('payments');
    }
};
