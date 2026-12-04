<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Section 7: Pelunasan Kasbon, Pencairan Up-Price Pemborong, & Retur Proyek (Tables 30-34)
     */
    public function up(): void
    {
        // 30. ar_payments
        Schema::create('ar_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id');
            $table->string('payment_number', 50)->unique();
            $table->unsignedBigInteger('customer_id');
            $table->unsignedBigInteger('financial_account_id')->nullable();
            $table->unsignedBigInteger('cashier_shift_id')->nullable();
            $table->dateTime('payment_date')->useCurrent();
            $table->decimal('amount', 15, 2);
            $table->enum('payment_method', ['CASH', 'TRANSFER', 'GIRO', 'DEPOSIT_USE'])->default('CASH');
            $table->string('reference_no', 100)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('branch_id', 'fk_arp_branch')->references('id')->on('branches');
            $table->foreign('customer_id', 'fk_arp_customer')->references('id')->on('customers');
            $table->foreign('financial_account_id', 'fk_arp_account')->references('id')->on('financial_accounts');
            $table->foreign('cashier_shift_id', 'fk_arp_shift')->references('id')->on('cashier_shifts');
            $table->foreign('created_by', 'fk_arp_user')->references('id')->on('users');
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE ar_payments ADD CONSTRAINT chk_arp_amount CHECK (amount > 0)');
        }

        // 31. ar_payment_allocations
        Schema::create('ar_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('ar_payment_id');
            $table->unsignedBigInteger('sales_invoice_id');
            $table->decimal('allocated_amount', 15, 2);

            $table->foreign('ar_payment_id', 'fk_arpa_payment')->references('id')->on('ar_payments')->cascadeOnDelete();
            $table->foreign('sales_invoice_id', 'fk_arpa_invoice')->references('id')->on('sales_invoices');
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE ar_payment_allocations ADD CONSTRAINT chk_arpa_alloc CHECK (allocated_amount > 0)');
        }

        // 32. contractor_markup_payouts
        Schema::create('contractor_markup_payouts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id');
            $table->string('payout_number', 50)->unique();
            $table->unsignedBigInteger('contractor_id');
            $table->unsignedBigInteger('financial_account_id');
            $table->unsignedBigInteger('cashier_shift_id')->nullable();
            $table->dateTime('payout_date')->useCurrent();
            $table->decimal('amount', 15, 2);
            $table->enum('payment_method', ['CASH', 'TRANSFER'])->default('CASH');
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('branch_id', 'fk_cmp_branch')->references('id')->on('branches');
            $table->foreign('contractor_id', 'fk_cmp_contractor')->references('id')->on('customers');
            $table->foreign('financial_account_id', 'fk_cmp_account')->references('id')->on('financial_accounts');
            $table->foreign('cashier_shift_id', 'fk_cmp_shift')->references('id')->on('cashier_shifts');
            $table->foreign('created_by', 'fk_cmp_user')->references('id')->on('users');
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE contractor_markup_payouts ADD CONSTRAINT chk_cmp_amount CHECK (amount > 0)');
        }

        // 33. sales_returns
        Schema::create('sales_returns', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id');
            $table->string('return_number', 50)->unique();
            $table->unsignedBigInteger('sales_invoice_id');
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('financial_account_id')->nullable();
            $table->dateTime('return_date')->useCurrent();
            $table->decimal('store_refund_amount', 15, 2)->default(0.00);
            $table->decimal('contractor_markup_deduction', 15, 2)->default(0.00);
            $table->decimal('total_refund_amount', 15, 2)->default(0.00);
            $table->enum('settlement_type', ['DEDUCT_AR', 'CASH_REFUND', 'ADD_DEPOSIT'])->default('DEDUCT_AR');
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('branch_id', 'fk_sr_branch')->references('id')->on('branches');
            $table->foreign('sales_invoice_id', 'fk_sr_invoice')->references('id')->on('sales_invoices');
            $table->foreign('customer_id', 'fk_sr_customer')->references('id')->on('customers');
            $table->foreign('warehouse_id', 'fk_sr_warehouse')->references('id')->on('warehouses');
            $table->foreign('financial_account_id', 'fk_sr_account')->references('id')->on('financial_accounts');
            $table->foreign('created_by', 'fk_sr_user')->references('id')->on('users');
        });

        // 34. sales_return_items
        Schema::create('sales_return_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sales_return_id');
            $table->unsignedBigInteger('sales_invoice_item_id');
            $table->unsignedBigInteger('product_id');
            $table->decimal('base_qty', 15, 4);
            $table->decimal('store_refund_unit_base', 15, 2);
            $table->decimal('markup_deduct_unit_base', 15, 2)->default(0.00);
            $table->decimal('subtotal', 15, 2);
            $table->enum('condition', ['GOOD', 'DAMAGED'])->default('GOOD');

            $table->foreign('sales_return_id', 'fk_sri_return')->references('id')->on('sales_returns')->cascadeOnDelete();
            $table->foreign('sales_invoice_item_id', 'fk_sri_sii')->references('id')->on('sales_invoice_items');
            $table->foreign('product_id', 'fk_sri_product')->references('id')->on('products');
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE sales_return_items ADD CONSTRAINT chk_sri_base_qty CHECK (base_qty > 0)');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sales_return_items');
        Schema::dropIfExists('sales_returns');
        Schema::dropIfExists('contractor_markup_payouts');
        Schema::dropIfExists('ar_payment_allocations');
        Schema::dropIfExists('ar_payments');
    }
};
