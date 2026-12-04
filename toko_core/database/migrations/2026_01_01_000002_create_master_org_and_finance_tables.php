<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Section 2: Kategori, Satuan, Gudang per Cabang, & Akun Keuangan (Tables 4-8)
     */
    public function up(): void
    {
        // 4. categories
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('name', 100);
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('parent_id', 'fk_cat_parent')->references('id')->on('categories')->nullOnDelete();
        });

        // 5. units
        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 50);
        });

        // 6. warehouses
        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id');
            $table->string('code', 20)->unique();
            $table->string('name', 100);
            $table->enum('type', ['STOREFRONT', 'WAREHOUSE'])->default('WAREHOUSE');
            $table->boolean('is_active')->default(true);

            $table->foreign('branch_id', 'fk_wh_branch')->references('id')->on('branches')->cascadeOnDelete();
        });

        // 7. financial_accounts
        Schema::create('financial_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id');
            $table->string('name', 100);
            $table->enum('account_type', ['CASH_DRAWER', 'SAFE', 'BANK'])->default('CASH_DRAWER');
            $table->string('account_number', 50)->nullable();
            $table->decimal('current_balance', 15, 2)->default(0.00);
            $table->boolean('is_active')->default(true);
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->foreign('branch_id', 'fk_fa_branch')->references('id')->on('branches')->cascadeOnDelete();
        });

        // 8. cashier_shifts
        Schema::create('cashier_shifts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('financial_account_id');
            $table->dateTime('opened_at')->useCurrent();
            $table->dateTime('closed_at')->nullable();
            $table->decimal('opening_cash', 15, 2)->default(0.00);
            $table->decimal('expected_closing_cash', 15, 2)->default(0.00);
            $table->decimal('actual_closing_cash', 15, 2)->nullable();
            $table->decimal('difference_amount', 15, 2)->nullable();
            $table->enum('status', ['OPEN', 'CLOSED'])->default('OPEN');
            $table->text('notes')->nullable();

            $table->foreign('branch_id', 'fk_cs_branch')->references('id')->on('branches');
            $table->foreign('user_id', 'fk_cs_user')->references('id')->on('users');
            $table->foreign('financial_account_id', 'fk_cs_account')->references('id')->on('financial_accounts');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('cashier_shifts');
        Schema::dropIfExists('financial_accounts');
        Schema::dropIfExists('warehouses');
        Schema::dropIfExists('units');
        Schema::dropIfExists('categories');
    }
};
