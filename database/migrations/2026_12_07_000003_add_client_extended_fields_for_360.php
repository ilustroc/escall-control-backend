<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            if (! Schema::hasColumn('clients', 'province')) {
                $table->string('province', 100)->nullable()->after('department');
            }
            if (! Schema::hasColumn('clients', 'district')) {
                $table->string('district', 100)->nullable()->after('province');
            }
        });

        Schema::table('client_accounts', function (Blueprint $table) {
            if (! Schema::hasColumn('client_accounts', 'product')) {
                $table->string('product', 120)->nullable()->after('account_number');
            }
            if (! Schema::hasColumn('client_accounts', 'sub_product')) {
                $table->string('sub_product', 120)->nullable()->after('product');
            }
            if (! Schema::hasColumn('client_accounts', 'vintage')) {
                $table->string('vintage', 80)->nullable()->after('sub_product');
            }
            if (! Schema::hasColumn('client_accounts', 'sub_vintage')) {
                $table->string('sub_vintage', 80)->nullable()->after('vintage');
            }
            if (! Schema::hasColumn('client_accounts', 'debt_type')) {
                $table->string('debt_type', 80)->nullable()->after('sub_vintage');
            }
            if (! Schema::hasColumn('client_accounts', 'judicial_status')) {
                $table->string('judicial_status', 80)->nullable()->after('debt_type');
            }
            if (! Schema::hasColumn('client_accounts', 'discount_amount')) {
                $table->decimal('discount_amount', 12, 2)->nullable()->after('total_debt');
            }
            if (! Schema::hasColumn('client_accounts', 'pending_balance')) {
                $table->decimal('pending_balance', 12, 2)->nullable()->after('discount_amount');
            }
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            foreach (['district', 'province'] as $col) {
                if (Schema::hasColumn('clients', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::table('client_accounts', function (Blueprint $table) {
            foreach (['pending_balance', 'discount_amount', 'judicial_status', 'debt_type', 'sub_vintage', 'vintage', 'sub_product', 'product'] as $col) {
                if (Schema::hasColumn('client_accounts', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
