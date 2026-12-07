<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Endurece longitudes e importes para compatibilidad exacta con Escall-Production
     * en MariaDB 10.6+ (InnoDB utf8mb4, límite de índice 3072 bytes):
     * - entity_name_raw: VARCHAR(255)
     * - account_number:  VARCHAR(150)
     * - document_number: VARCHAR(64)
     * - phone/alt_phone: VARCHAR(64)
     * - importes:        DECIMAL(20,6) (paridad exacta con asignaciones de Escall-Production)
     */
    public function up(): void
    {
        if (Schema::hasTable('clients')) {
            Schema::table('clients', function (Blueprint $table) {
                $table->string('document_number', 64)->change();
                $table->string('phone', 64)->nullable()->change();
                $table->string('alt_phone', 64)->nullable()->change();
            });
        }

        if (Schema::hasTable('client_accounts')) {
            Schema::table('client_accounts', function (Blueprint $table) {
                if (Schema::hasColumn('client_accounts', 'entity_name_raw')) {
                    $table->string('entity_name_raw', 255)->nullable()->change();
                }
                $table->string('account_number', 150)->change();
                $table->decimal('capital_amount', 20, 6)->default(0)->change();
                $table->decimal('interest_amount', 20, 6)->default(0)->change();
                $table->decimal('total_debt', 20, 6)->default(0)->change();
                $table->decimal('accumulated_payment', 20, 6)->default(0)->change();
            });
        }

        if (Schema::hasTable('interactions')) {
            Schema::table('interactions', function (Blueprint $table) {
                $table->string('document_number', 64)->change();
                $table->string('phone', 64)->nullable()->change();
                $table->decimal('commitment_amount_raw', 20, 6)->nullable()->change();
            });
        }

        if (Schema::hasTable('payment_promises')) {
            Schema::table('payment_promises', function (Blueprint $table) {
                $table->decimal('amount', 20, 6)->change();
                $table->decimal('fulfilled_amount', 20, 6)->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        // No reducir longitudes ni precisión en rollback para evitar truncamiento de datos reales.
    }
};
