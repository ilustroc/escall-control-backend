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
        Schema::create('file_imports', function (Blueprint $table) {
            $table->id();
            $table->string('file_type', 30)->comment('assignments, payments');
            $table->string('file_name', 255);
            $table->string('file_hash', 64)->nullable()->index()->comment('SHA-256 del contenido');
            $table->string('period', 10)->nullable()->comment('Periodo contable/operativo YYYYMM');
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('valid_rows')->default(0);
            $table->unsignedInteger('observed_rows')->default(0);
            $table->string('status', 30)->default('pending')->comment('pending, processing, completed, observed, failed');
            $table->foreignId('imported_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->index(['file_type', 'status', 'created_at']);
        });

        Schema::create('file_import_observations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('file_import_id')->constrained('file_imports')->cascadeOnDelete();
            $table->unsignedInteger('row_number')->comment('Fila en el archivo original');
            $table->string('column_name', 100)->nullable();
            $table->text('received_value')->nullable();
            $table->string('severity', 20)->default('warning')->comment('warning, error, info');
            $table->text('issue_message');
            $table->timestamps();

            $table->index(['file_import_id', 'severity']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('file_import_observations');
        Schema::dropIfExists('file_imports');
    }
};
