<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('clients', function (Blueprint $table) {
            $table->id();
            $table->string('document_type', 20)->default('DNI');
            $table->string('document_number', 20)->index();
            $table->string('full_name', 200)->index();
            $table->string('phone', 30)->nullable();
            $table->string('alt_phone', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('address', 255)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('department', 100)->nullable();
            $table->timestamps();

            $table->unique(['document_type', 'document_number']);
        });

        Schema::create('client_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->foreignId('portfolio_id')->constrained('portfolios')->restrictOnDelete();
            $table->string('account_number', 50)->index(); // Identificador externo CADENA
            $table->decimal('capital_amount', 14, 2)->default(0.00);
            $table->decimal('interest_amount', 14, 2)->default(0.00);
            $table->decimal('total_debt', 14, 2)->default(0.00);
            $table->decimal('accumulated_payment', 14, 2)->default(0.00); // ACUM_PAGO histórico en asignación
            $table->string('currency', 10)->default('PEN');
            $table->string('debt_age_bucket', 50)->nullable();
            $table->string('status', 30)->default('activa');
            $table->timestamps();

            $table->index(['client_id', 'portfolio_id']);
        });

        Schema::create('assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_account_id')->constrained('client_accounts')->cascadeOnDelete();
            $table->foreignId('assignment_period_id')->constrained('assignment_periods')->cascadeOnDelete();
            $table->foreignId('advisor_id')->nullable()->constrained('advisors')->nullOnDelete();
            $table->dateTime('assigned_at');
            $table->string('status', 30)->default('vigente');
            $table->timestamps();

            $table->unique(['client_account_id', 'assignment_period_id']);
            $table->index(['advisor_id', 'assignment_period_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('assignments');
        Schema::dropIfExists('client_accounts');
        Schema::dropIfExists('clients');
    }
};
