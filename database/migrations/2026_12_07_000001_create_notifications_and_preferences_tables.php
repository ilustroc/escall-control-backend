<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('category', 40)->default('alert');
            $table->string('category_label', 80)->default('Alerta operativa');
            $table->string('title', 180);
            $table->text('message');
            $table->string('related_path', 180)->default('/alertas');
            $table->unsignedBigInteger('related_alert_id')->nullable()->index();
            $table->boolean('is_read')->default(false)->index();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'is_read', 'created_at'], 'idx_user_notif_unread');
        });

        Schema::create('user_notification_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->boolean('browser_enabled')->default(false);
            $table->boolean('alerts_critical')->default(true);
            $table->boolean('promises_due')->default(true);
            $table->boolean('sync_errors')->default(true);
            $table->boolean('imports_finished')->default(true);
            $table->boolean('documents_ready')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_notification_preferences');
        Schema::dropIfExists('user_notifications');
    }
};
