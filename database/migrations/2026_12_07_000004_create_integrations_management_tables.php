<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_configs', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 60)->unique();
            $table->string('display_name', 120);
            $table->string('category', 40)->default('external'); // external | infrastructure | browser | internal
            $table->boolean('enabled')->default(false);
            $table->string('configuration_source', 40)->default('system'); // system | server
            $table->string('status', 40)->default('unconfigured')->index();
            $table->json('settings')->nullable(); // Solo parámetros no sensibles (remitente, categorías, etc.)
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->string('last_error_code', 120)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('integration_credentials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('integration_id')->constrained('integration_configs')->cascadeOnDelete();
            $table->string('credential_name', 80);
            $table->longText('encrypted_value'); // Cifrado reversible nativo de Laravel (Crypt)
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['integration_id', 'credential_name'], 'uq_integration_credential_key');
        });

        Schema::create('integration_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('integration_id')->constrained('integration_configs')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 60)->index();
            $table->string('result', 40);
            $table->json('metadata')->nullable(); // Metadatos sanitizados; nunca contiene secretos
            $table->timestamp('created_at')->useCurrent();

            $table->index(['integration_id', 'created_at'], 'idx_integration_audit_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_audit_logs');
        Schema::dropIfExists('integration_credentials');
        Schema::dropIfExists('integration_configs');
    }
};
