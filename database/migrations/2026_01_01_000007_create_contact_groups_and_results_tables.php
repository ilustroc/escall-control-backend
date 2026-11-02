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
        Schema::create('contact_groups', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique(); // CD, CI, IL, NC
            $table->string('name', 100)->unique(); // CONTACTO DIRECTO, INDIRECTO, ILOCALIZADO, NO CONTACTO
            $table->unsignedInteger('display_order')->default(1);
            $table->timestamps();
        });

        Schema::create('contact_results', function (Blueprint $table) {
            $table->id(); // IDs 1 a 15 coinciden con el catálogo oficial
            $table->foreignId('contact_group_id')->constrained('contact_groups')->restrictOnDelete();
            $table->string('code', 50)->unique();
            $table->string('name', 150)->unique();
            $table->boolean('is_effective_contact')->default(false);
            $table->boolean('generates_promise')->default(false);
            $table->timestamps();

            $table->index(['contact_group_id', 'is_effective_contact']);
        });

        Schema::create('contact_result_aliases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_result_id')->constrained('contact_results')->cascadeOnDelete();
            $table->string('alias_raw', 255)->index();
            $table->timestamps();

            $table->unique(['contact_result_id', 'alias_raw']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('contact_result_aliases');
        Schema::dropIfExists('contact_results');
        Schema::dropIfExists('contact_groups');
    }
};
