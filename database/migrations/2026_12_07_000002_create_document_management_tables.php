<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_templates', function (Blueprint $table) {
            $table->id();
            $table->string('code', 60)->unique();
            $table->string('name', 160);
            $table->text('description')->nullable();
            $table->string('document_type', 100);
            $table->string('file_name', 200);
            $table->string('storage_path', 255)->nullable();
            $table->string('current_version', 20)->default('1.0');
            $table->boolean('active')->default(true)->index();
            $table->foreignId('responsible_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('document_template_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_template_id')->constrained('document_templates')->cascadeOnDelete();
            $table->string('version', 20);
            $table->string('file_name', 200);
            $table->string('storage_path', 255)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('author_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['document_template_id', 'version'], 'uq_doc_tpl_version');
        });

        Schema::create('document_template_variables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_template_id')->constrained('document_templates')->cascadeOnDelete();
            $table->string('variable_key', 80);
            $table->string('label', 140)->nullable();
            $table->boolean('is_authorized')->default(true);
            $table->timestamps();

            $table->unique(['document_template_id', 'variable_key'], 'uq_doc_tpl_var');
        });

        Schema::create('generated_documents', function (Blueprint $table) {
            $table->id();
            $table->string('code', 60)->unique();
            $table->foreignId('document_template_id')->nullable()->constrained('document_templates')->nullOnDelete();
            $table->string('template_name', 160);
            $table->string('template_version', 20)->default('1.0');
            $table->string('document_type', 100);
            $table->foreignId('client_id')->nullable()->constrained('clients')->nullOnDelete();
            $table->string('operation_code', 80)->nullable();
            $table->foreignId('generated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('format', 10)->default('DOCX');
            $table->string('engine', 120)->default('PHPWord');
            $table->string('status', 40)->default('Completado')->index();
            $table->string('storage_path', 255)->nullable();
            $table->json('variables_payload')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();
        });

        Schema::create('document_conversion_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('generated_document_id')->constrained('generated_documents')->cascadeOnDelete();
            $table->string('provider', 50)->default('ilovepdf');
            $table->string('status', 40);
            $table->string('external_task_id', 120)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->text('message')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_conversion_logs');
        Schema::dropIfExists('generated_documents');
        Schema::dropIfExists('document_template_variables');
        Schema::dropIfExists('document_template_versions');
        Schema::dropIfExists('document_templates');
    }
};
