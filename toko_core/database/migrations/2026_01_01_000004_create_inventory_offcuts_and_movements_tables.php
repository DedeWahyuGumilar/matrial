<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Section 4: Stok Multi-Gudang, Barang Potongan, & Mutasi Ledger (Tables 12-16)
     */
    public function up(): void
    {
        // 12. inventory_stocks
        Schema::create('inventory_stocks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->decimal('base_qty', 15, 4)->default(0.0000);
            $table->decimal('reserved_base_qty', 15, 4)->default(0.0000);
            $table->decimal('available_base_qty', 15, 4)->storedAs('base_qty - reserved_base_qty');
            $table->decimal('min_warehouse_qty_base', 15, 4)->default(0.0000);
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->unique(['product_id', 'warehouse_id'], 'uq_stock_prod_wh');
            $table->foreign('product_id', 'fk_is_product')->references('id')->on('products')->cascadeOnDelete();
            $table->foreign('warehouse_id', 'fk_is_warehouse')->references('id')->on('warehouses')->cascadeOnDelete();
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE inventory_stocks ADD CONSTRAINT chk_inv_base_qty CHECK (base_qty >= 0)');
            DB::statement('ALTER TABLE inventory_stocks ADD CONSTRAINT chk_inv_reserved_qty CHECK (reserved_base_qty >= 0)');
        }

        // 13. product_offcuts
        Schema::create('product_offcuts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->decimal('length_base', 15, 4);
            $table->enum('status', ['AVAILABLE', 'RESERVED', 'SOLD', 'SCRAPPED'])->default('AVAILABLE');
            $table->string('source_reference', 50)->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->index(['product_id', 'warehouse_id', 'status', 'length_base'], 'idx_offcut_lookup');
            $table->foreign('product_id', 'fk_poff_product')->references('id')->on('products')->cascadeOnDelete();
            $table->foreign('warehouse_id', 'fk_poff_warehouse')->references('id')->on('warehouses')->cascadeOnDelete();
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE product_offcuts ADD CONSTRAINT chk_offcut_length CHECK (length_base > 0)');
        }

        // 14. stock_transfers
        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->string('transfer_number', 50)->unique();
            $table->unsignedBigInteger('from_warehouse_id');
            $table->unsignedBigInteger('to_warehouse_id');
            $table->enum('status', ['DRAFT', 'COMPLETED', 'CANCELLED'])->default('DRAFT');
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('from_warehouse_id', 'fk_st_from_wh')->references('id')->on('warehouses');
            $table->foreign('to_warehouse_id', 'fk_st_to_wh')->references('id')->on('warehouses');
            $table->foreign('created_by', 'fk_st_user')->references('id')->on('users');
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE stock_transfers ADD CONSTRAINT chk_st_diff_wh CHECK (from_warehouse_id <> to_warehouse_id)');
        }

        // 15. stock_transfer_items
        Schema::create('stock_transfer_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('stock_transfer_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_uom_id');
            $table->decimal('qty', 15, 4);
            $table->decimal('base_qty', 15, 4);

            $table->foreign('stock_transfer_id', 'fk_sti_transfer')->references('id')->on('stock_transfers')->cascadeOnDelete();
            $table->foreign('product_id', 'fk_sti_product')->references('id')->on('products');
            $table->foreign('product_uom_id', 'fk_sti_uom')->references('id')->on('product_uoms');
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE stock_transfer_items ADD CONSTRAINT chk_sti_qty CHECK (qty > 0 AND base_qty > 0)');
        }

        // 16. stock_movements
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->enum('movement_type', [
                'IN_PURCHASE',
                'OUT_DELIVERY',
                'IN_RETURN',
                'TRANSFER_OUT',
                'TRANSFER_IN',
                'ADJUSTMENT',
                'OFFCUT_CONVERSION',
            ]);
            $table->string('reference_type', 50);
            $table->unsignedBigInteger('reference_id');
            $table->decimal('base_qty_delta', 15, 4);
            $table->decimal('balance_after', 15, 4);
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->dateTime('created_at')->useCurrent();

            $table->index(['product_id', 'warehouse_id', 'created_at'], 'idx_sm_prod_wh');
            $table->foreign('product_id', 'fk_sm_product')->references('id')->on('products');
            $table->foreign('warehouse_id', 'fk_sm_warehouse')->references('id')->on('warehouses');
            $table->foreign('created_by', 'fk_sm_user')->references('id')->on('users');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('stock_transfer_items');
        Schema::dropIfExists('stock_transfers');
        Schema::dropIfExists('product_offcuts');
        Schema::dropIfExists('inventory_stocks');
    }
};
