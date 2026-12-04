<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Section 6: Pelanggan, Penjualan (POS), Up-Price Pemborong, & Surat Jalan (Tables 24-29)
     */
    public function up(): void
    {
        // 24. customers
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 150);
            $table->string('phone', 30)->nullable();
            $table->text('address')->nullable();
            $table->enum('tier', ['RETAIL', 'TUKANG', 'KONTRAKTOR'])->default('RETAIL');
            $table->decimal('credit_limit', 15, 2)->default(0.00);
            $table->decimal('current_ar_balance', 15, 2)->default(0.00);
            $table->decimal('deposit_balance', 15, 2)->default(0.00);
            $table->decimal('markup_payable_balance', 15, 2)->default(0.00);
            $table->boolean('is_active')->default(true);
            $table->dateTime('created_at')->useCurrent();
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE customers ADD CONSTRAINT chk_cust_balances CHECK (current_ar_balance >= 0 AND deposit_balance >= 0 AND markup_payable_balance >= 0)');
        }

        // 25. sales_invoices
        Schema::create('sales_invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('cashier_shift_id')->nullable();
            $table->string('invoice_number', 50)->unique();
            $table->unsignedInteger('daily_queue_no')->default(1);
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('contractor_id')->nullable();
            $table->dateTime('invoice_date')->useCurrent();
            $table->date('due_date')->nullable();

            // Pemisahan omzet toko vs titipan selisih harga pemborong
            $table->decimal('store_subtotal', 15, 2)->default(0.00);
            $table->decimal('contractor_markup_total', 15, 2)->default(0.00);
            $table->decimal('discount_amount', 15, 2)->default(0.00);
            $table->decimal('shipping_fee', 15, 2)->default(0.00);
            $table->decimal('grand_total', 15, 2)->default(0.00);
            $table->decimal('paid_amount', 15, 2)->default(0.00);
            $table->decimal('previous_ar_balance', 15, 2)->default(0.00);

            $table->enum('status', ['HOLD', 'COMPLETED', 'VOID'])->default('COMPLETED');
            $table->enum('payment_status', ['UNPAID', 'PARTIAL', 'PAID'])->default('PAID');
            $table->enum('delivery_status', ['PENDING', 'PARTIAL', 'COMPLETED'])->default('COMPLETED');

            // Kontrol cetak thermal
            $table->unsignedInteger('print_count')->default(0);
            $table->dateTime('last_printed_at')->nullable();

            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->dateTime('created_at')->useCurrent();

            $table->index(['branch_id', 'invoice_date'], 'idx_si_branch_date');
            $table->index(['customer_id', 'payment_status', 'delivery_status'], 'idx_si_cust_status');
            $table->foreign('branch_id', 'fk_si_branch')->references('id')->on('branches');
            $table->foreign('cashier_shift_id', 'fk_si_shift')->references('id')->on('cashier_shifts');
            $table->foreign('customer_id', 'fk_si_customer')->references('id')->on('customers');
            $table->foreign('contractor_id', 'fk_si_contractor')->references('id')->on('customers');
            $table->foreign('created_by', 'fk_si_creator')->references('id')->on('users');
            $table->foreign('approved_by', 'fk_si_approver')->references('id')->on('users');
        });

        // 26. sales_invoice_items
        Schema::create('sales_invoice_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sales_invoice_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_uom_id');
            $table->unsignedBigInteger('offcut_id')->nullable();
            $table->decimal('qty', 15, 4);
            $table->decimal('conversion_rate', 15, 4);
            $table->decimal('base_qty', 15, 4);
            $table->decimal('delivered_base_qty', 15, 4)->default(0.0000);

            // Rincian harga dasar toko vs up-price pemborong
            $table->decimal('store_unit_price', 15, 2);
            $table->decimal('contractor_markup_unit', 15, 2)->default(0.00);
            $table->decimal('printed_unit_price', 15, 2);

            $table->decimal('discount_amount', 15, 2)->default(0.00);
            $table->decimal('store_subtotal', 15, 2);
            $table->decimal('contractor_markup_subtotal', 15, 2)->default(0.00);
            $table->decimal('subtotal', 15, 2);
            $table->decimal('cost_snapshot', 15, 2);

            $table->foreign('sales_invoice_id', 'fk_sii_invoice')->references('id')->on('sales_invoices')->cascadeOnDelete();
            $table->foreign('product_id', 'fk_sii_product')->references('id')->on('products');
            $table->foreign('product_uom_id', 'fk_sii_uom')->references('id')->on('product_uoms');
            $table->foreign('offcut_id', 'fk_sii_offcut')->references('id')->on('product_offcuts')->nullOnDelete();
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE sales_invoice_items ADD CONSTRAINT chk_sii_qty CHECK (qty > 0)');
        }

        // 27. sales_payments
        Schema::create('sales_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sales_invoice_id');
            $table->unsignedBigInteger('financial_account_id')->nullable();
            $table->unsignedBigInteger('cashier_shift_id')->nullable();
            $table->enum('payment_method', ['CASH', 'TRANSFER', 'QRIS', 'DEPOSIT_USE'])->default('CASH');
            $table->decimal('amount', 15, 2);
            $table->string('reference_no', 100)->nullable();
            $table->dateTime('paid_at')->useCurrent();
            $table->unsignedBigInteger('created_by');

            $table->foreign('sales_invoice_id', 'fk_spay_invoice')->references('id')->on('sales_invoices')->cascadeOnDelete();
            $table->foreign('financial_account_id', 'fk_spay_account')->references('id')->on('financial_accounts');
            $table->foreign('cashier_shift_id', 'fk_spay_shift')->references('id')->on('cashier_shifts');
            $table->foreign('created_by', 'fk_spay_user')->references('id')->on('users');
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE sales_payments ADD CONSTRAINT chk_spay_amount CHECK (amount > 0)');
        }

        // 28. delivery_orders
        Schema::create('delivery_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id');
            $table->string('do_number', 50)->unique();
            $table->unsignedBigInteger('sales_invoice_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->dateTime('delivery_date')->useCurrent();
            $table->unsignedBigInteger('driver_id')->nullable();
            $table->string('vehicle_plate', 20)->nullable();
            $table->text('shipping_address')->nullable();
            $table->string('recipient_name', 100)->nullable();
            $table->enum('status', ['DRAFT', 'SHIPPED', 'DELIVERED', 'CANCELLED'])->default('SHIPPED');
            $table->unsignedInteger('print_count')->default(0);
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('branch_id', 'fk_do_branch')->references('id')->on('branches');
            $table->foreign('sales_invoice_id', 'fk_do_invoice')->references('id')->on('sales_invoices');
            $table->foreign('warehouse_id', 'fk_do_warehouse')->references('id')->on('warehouses');
            $table->foreign('driver_id', 'fk_do_driver')->references('id')->on('users');
            $table->foreign('created_by', 'fk_do_user')->references('id')->on('users');
        });

        // 29. delivery_order_items
        Schema::create('delivery_order_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('delivery_order_id');
            $table->unsignedBigInteger('sales_invoice_item_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_uom_id');
            $table->decimal('qty', 15, 4);
            $table->decimal('base_qty', 15, 4);

            $table->foreign('delivery_order_id', 'fk_doi_do')->references('id')->on('delivery_orders')->cascadeOnDelete();
            $table->foreign('sales_invoice_item_id', 'fk_doi_sii')->references('id')->on('sales_invoice_items');
            $table->foreign('product_id', 'fk_doi_product')->references('id')->on('products');
            $table->foreign('product_uom_id', 'fk_doi_uom')->references('id')->on('product_uoms');
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE delivery_order_items ADD CONSTRAINT chk_doi_qty CHECK (qty > 0 AND base_qty > 0)');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('delivery_order_items');
        Schema::dropIfExists('delivery_orders');
        Schema::dropIfExists('sales_payments');
        Schema::dropIfExists('sales_invoice_items');
        Schema::dropIfExists('sales_invoices');
        Schema::dropIfExists('customers');
    }
};
