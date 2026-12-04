<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Section 3: Master Produk, Multi-Satuan (UoM), & Harga Bertingkat (Tables 9-11)
     */
    public function up(): void
    {
        // 9. products
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('category_id')->nullable();
            $table->string('sku', 50)->nullable()->unique();
            $table->string('short_code', 20)->unique();
            $table->string('name', 150);
            $table->text('image_url')->nullable();
            $table->unsignedBigInteger('base_unit_id');

            // Konfigurasi barang potongan (pipa, kabel, seng, selang)
            $table->boolean('is_cuttable')->default(false);
            $table->decimal('standard_length_base', 15, 4)->nullable();
            $table->decimal('min_usable_offcut_base', 15, 4)->nullable();

            // Kontrol stok & HPP
            $table->decimal('min_stock_alert_base', 15, 4)->default(0.0000);
            $table->decimal('weighted_avg_cost', 15, 2)->default(0.00);
            $table->boolean('is_active')->default(true);
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->index(['short_code', 'sku', 'name'], 'idx_prod_search');
            $table->foreign('category_id', 'fk_prod_cat')->references('id')->on('categories')->nullOnDelete();
            $table->foreign('base_unit_id', 'fk_prod_base_unit')->references('id')->on('units');
        });

        // 10. product_uoms
        Schema::create('product_uoms', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('conversion_rate', 15, 4);
            $table->boolean('is_base_unit')->default(false);
            $table->boolean('is_default_sell')->default(false);
            $table->boolean('is_default_purchase')->default(false);

            $table->unique(['product_id', 'unit_id'], 'uq_prod_unit');
            $table->foreign('product_id', 'fk_pu_product')->references('id')->on('products')->cascadeOnDelete();
            $table->foreign('unit_id', 'fk_pu_unit')->references('id')->on('units');
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE product_uoms ADD CONSTRAINT chk_product_uoms_rate CHECK (conversion_rate > 0)');
        }

        // 11. product_prices
        Schema::create('product_prices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_uom_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->enum('customer_tier', ['RETAIL', 'TUKANG', 'KONTRAKTOR']);
            $table->decimal('sell_price', 15, 2);
            $table->decimal('min_margin_pct', 5, 2)->default(5.00);
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->index(['product_uom_id', 'customer_tier', 'branch_id'], 'idx_pp_lookup');
            $table->foreign('product_uom_id', 'fk_pp_uom')->references('id')->on('product_uoms')->cascadeOnDelete();
            $table->foreign('branch_id', 'fk_pp_branch')->references('id')->on('branches')->cascadeOnDelete();
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE product_prices ADD CONSTRAINT chk_product_prices_sell CHECK (sell_price >= 0)');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('product_prices');
        Schema::dropIfExists('product_uoms');
        Schema::dropIfExists('products');
    }
};
