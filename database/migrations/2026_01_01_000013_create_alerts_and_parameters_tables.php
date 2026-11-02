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
        Schema::create('operational_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('code', 50)->index();
            $table->string('title', 150);
            $table->text('description');
            $table->string('severity', 20)->default('info')->comment('info, warning, danger');
            $table->string('category', 50)->default('general')->comment('pdp, coverage, sync, quality, general');
            $table->unsignedInteger('count')->default(1);
            $table->string('target_route', 100)->nullable();
            $table->boolean('is_acknowledged')->default(false);
            $table->dateTime('acknowledged_at')->nullable();
            $table->foreignId('advisor_id')->nullable()->constrained('advisors')->cascadeOnDelete();
            $table->foreignId('portfolio_id')->nullable()->constrained('portfolios')->cascadeOnDelete();
            $table->timestamps();

            $table->index(['severity', 'is_acknowledged']);
            $table->index(['advisor_id', 'is_acknowledged']);
        });

        Schema::create('system_parameters', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->unique();
            $table->text('value');
            $table->string('type', 20)->default('string')->comment('string, integer, float, boolean, json');
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 100);
            $table->string('entity_type', 100)->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();

            $table->index(['entity_type', 'entity_id']);
            $table->index(['user_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('system_parameters');
        Schema::dropIfExists('operational_alerts');
    }
};
