<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Section 5: Pembelian Supplier, Barang Bonus, & Utang Supplier per Cabang (Tables 17-23)
     */
    public function up(): void
    {
        // 17. suppliers
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 150);
            $table->string('phone', 30)->nullable();
            $table->text('address')->nullable();
            $table->integer('default_payment_terms_days')->default(0);
            $table->boolean('is_active')->default(true);
            $table->dateTime('created_at')->useCurrent();
        });

        // 18. purchase_orders
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id');
            $table->string('po_number', 50)->unique();
            $table->unsignedBigInteger('supplier_id');
            $table->date('order_date');
            $table->enum('status', ['DRAFT', 'SENT', 'PARTIAL_RECEIVED', 'COMPLETED', 'CANCELLED'])->default('DRAFT');
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('branch_id', 'fk_po_branch')->references('id')->on('branches');
            $table->foreign('supplier_id', 'fk_po_supplier')->references('id')->on('suppliers');
            $table->foreign('created_by', 'fk_po_user')->references('id')->on('users');
        });

        // 19. purchase_order_items
        Schema::create('purchase_order_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('purchase_order_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_uom_id');
            $table->decimal('ordered_qty', 15, 4);
            $table->decimal('estimated_unit_cost', 15, 2)->default(0.00);

            $table->foreign('purchase_order_id', 'fk_poi_po')->references('id')->on('purchase_orders')->cascadeOnDelete();
            $table->foreign('product_id', 'fk_poi_product')->references('id')->on('products');
            $table->foreign('product_uom_id', 'fk_poi_uom')->references('id')->on('product_uoms');
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE purchase_order_items ADD CONSTRAINT chk_poi_ordered_qty CHECK (ordered_qty > 0)');
        }

        // 20. purchase_receipts
        Schema::create('purchase_receipts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id');
            $table->string('receipt_number', 50)->unique();
            $table->string('supplier_invoice_number', 50)->nullable();
            $table->unsignedBigInteger('purchase_order_id')->nullable();
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->dateTime('receipt_date')->useCurrent();
            $table->date('due_date')->nullable();
            $table->enum('pricing_status', ['UNPRICED', 'PRICED'])->default('PRICED');
            $table->decimal('unloading_cost', 15, 2)->default(0.00);
            $table->unsignedBigInteger('unloading_account_id')->nullable();
            $table->decimal('total_amount', 15, 2)->default(0.00);
            $table->decimal('paid_amount', 15, 2)->default(0.00);
            $table->enum('payment_status', ['UNPAID', 'PARTIAL', 'PAID'])->default('UNPAID');
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('branch_id', 'fk_pr_branch')->references('id')->on('branches');
            $table->foreign('purchase_order_id', 'fk_pr_po')->references('id')->on('purchase_orders')->nullOnDelete();
            $table->foreign('supplier_id', 'fk_pr_supplier')->references('id')->on('suppliers');
            $table->foreign('warehouse_id', 'fk_pr_warehouse')->references('id')->on('warehouses');
            $table->foreign('unloading_account_id', 'fk_pr_unload_acc')->references('id')->on('financial_accounts');
            $table->foreign('created_by', 'fk_pr_user')->references('id')->on('users');
        });

        // 21. purchase_receipt_items
        Schema::create('purchase_receipt_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('purchase_receipt_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_uom_id');
            $table->decimal('paid_qty', 15, 4)->default(0.0000);
            $table->decimal('bonus_qty', 15, 4)->default(0.0000);
            $table->decimal('rejected_qty', 15, 4)->default(0.0000);
            $table->decimal('conversion_rate', 15, 4);
            $table->decimal('total_base_qty_in', 15, 4);
            $table->decimal('unit_cost', 15, 2)->default(0.00);
            $table->decimal('subtotal', 15, 2)->default(0.00);

            $table->foreign('purchase_receipt_id', 'fk_pri_receipt')->references('id')->on('purchase_receipts')->cascadeOnDelete();
            $table->foreign('product_id', 'fk_pri_product')->references('id')->on('products');
            $table->foreign('product_uom_id', 'fk_pri_uom')->references('id')->on('product_uoms');
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE purchase_receipt_items ADD CONSTRAINT chk_pri_qtys CHECK (paid_qty >= 0 AND bonus_qty >= 0 AND rejected_qty >= 0 AND unit_cost >= 0)');
        }

        // 22. supplier_payments
        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id');
            $table->string('payment_number', 50)->unique();
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('financial_account_id');
            $table->dateTime('payment_date')->useCurrent();
            $table->decimal('amount', 15, 2);
            $table->enum('payment_method', ['CASH', 'TRANSFER', 'GIRO'])->default('TRANSFER');
            $table->string('reference_no', 100)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('branch_id', 'fk_sp_branch')->references('id')->on('branches');
            $table->foreign('supplier_id', 'fk_sp_supplier')->references('id')->on('suppliers');
            $table->foreign('financial_account_id', 'fk_sp_account')->references('id')->on('financial_accounts');
            $table->foreign('created_by', 'fk_sp_user')->references('id')->on('users');
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE supplier_payments ADD CONSTRAINT chk_sp_amount CHECK (amount > 0)');
        }

        // 23. supplier_payment_allocations
        Schema::create('supplier_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('supplier_payment_id');
            $table->unsignedBigInteger('purchase_receipt_id');
            $table->decimal('allocated_amount', 15, 2);

            $table->foreign('supplier_payment_id', 'fk_spa_payment')->references('id')->on('supplier_payments')->cascadeOnDelete();
            $table->foreign('purchase_receipt_id', 'fk_spa_receipt')->references('id')->on('purchase_receipts');
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE supplier_payment_allocations ADD CONSTRAINT chk_spa_alloc CHECK (allocated_amount > 0)');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('supplier_payment_allocations');
        Schema::dropIfExists('supplier_payments');
        Schema::dropIfExists('purchase_receipt_items');
        Schema::dropIfExists('purchase_receipts');
        Schema::dropIfExists('purchase_order_items');
        Schema::dropIfExists('purchase_orders');
        Schema::dropIfExists('suppliers');
    }
};
