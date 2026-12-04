<?php

namespace Tests\Feature;

use App\Enums\CustomerTier;
use App\Models\Branch;
use App\Models\CashTransaction;
use App\Models\FinancialAccount;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\ProductOffcut;
use App\Models\ProductPrice;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\BranchContext;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Phase1SchemaAndBranchScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        BranchContext::clear();
        parent::tearDown();
    }

    public function test_all_35_domain_tables_exist(): void
    {
        $expectedTables = [
            // Section 1
            'branches', 'users', 'user_branches',
            // Section 2
            'categories', 'units', 'warehouses', 'financial_accounts', 'cashier_shifts',
            // Section 3
            'products', 'product_uoms', 'product_prices',
            // Section 4
            'inventory_stocks', 'product_offcuts', 'stock_transfers', 'stock_transfer_items', 'stock_movements',
            // Section 5
            'suppliers', 'purchase_orders', 'purchase_order_items', 'purchase_receipts',
            'purchase_receipt_items', 'supplier_payments', 'supplier_payment_allocations',
            // Section 6
            'customers', 'sales_invoices', 'sales_invoice_items', 'sales_payments',
            'delivery_orders', 'delivery_order_items',
            // Section 7
            'ar_payments', 'ar_payment_allocations', 'contractor_markup_payouts',
            'sales_returns', 'sales_return_items',
            // Section 8
            'cash_transactions',
        ];

        $this->assertCount(35, $expectedTables);

        foreach ($expectedTables as $table) {
            $this->assertTrue(Schema::hasTable($table), "Expected table [{$table}] to exist.");
        }
    }

    public function test_indonesian_building_material_seeders_and_generated_columns_work(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertEquals(2, Branch::query()->count());
        $this->assertEquals(7, User::query()->count());
        $this->assertEquals(4, Warehouse::withoutBranchScope()->count());
        $this->assertEquals(6, FinancialAccount::withoutBranchScope()->count());
        $this->assertEquals(6, CashTransaction::withoutBranchScope()->count());
        $this->assertGreaterThanOrEqual(10, Product::query()->count());
        $this->assertGreaterThanOrEqual(5, ProductOffcut::query()->where('status', 'AVAILABLE')->count());

        // Verify Owner PIN verification
        $owner = User::query()->where('username', 'owner')->firstOrFail();
        $this->assertTrue($owner->isOwner());
        $this->assertTrue($owner->verifyPin('123456'));
        $this->assertFalse($owner->verifyPin('999999'));

        // Verify Branch Price Override vs Global Tiered Price (Semen Tiga Roda 50Kg - SAK)
        $branch1 = Branch::query()->where('code', 'TOKO-01')->firstOrFail();
        $branch2 = Branch::query()->where('code', 'TOKO-02')->firstOrFail();

        $semen = Product::query()->where('short_code', 'SMN-TR50')->firstOrFail();
        $sakUom = $semen->uoms()->whereHas('unit', fn ($q) => $q->where('code', 'SAK'))->firstOrFail();

        $priceBranch1 = ProductPrice::resolveForUom($sakUom->id, CustomerTier::RETAIL, $branch1->id);
        $priceBranch2 = ProductPrice::resolveForUom($sakUom->id, CustomerTier::RETAIL, $branch2->id);
        $priceKontraktor1 = ProductPrice::resolveForUom($sakUom->id, CustomerTier::KONTRAKTOR, $branch1->id);

        $this->assertEquals(66000.00, (float) $priceBranch1->sell_price);
        $this->assertEquals(67000.00, (float) $priceBranch2->sell_price);
        $this->assertEquals(63000.00, (float) $priceKontraktor1->sell_price);

        // Verify MySQL STORED GENERATED column available_base_qty = base_qty - reserved_base_qty
        $stock = InventoryStock::query()->where('product_id', $semen->id)->firstOrFail();
        $initialBase = (float) $stock->base_qty;
        $stock->update(['reserved_base_qty' => 250.0000]);
        $stock->refresh();

        $this->assertEquals($initialBase - 250.0000, (float) $stock->available_base_qty);
    }

    public function test_belongs_to_branch_global_scope_isolates_branches_and_allows_owner_consolidation(): void
    {
        $this->seed(DatabaseSeeder::class);

        $branch1 = Branch::query()->where('code', 'TOKO-01')->firstOrFail();
        $branch2 = Branch::query()->where('code', 'TOKO-02')->firstOrFail();
        $kasir1 = User::query()->where('username', 'kasir1')->firstOrFail();
        $owner = User::query()->where('username', 'owner')->firstOrFail();

        // 1. Kasir 1 logged in -> strictly sees only TOKO-01 warehouses & accounts
        Auth::login($kasir1);
        $this->assertEquals(2, Warehouse::query()->count());
        $this->assertTrue(Warehouse::query()->pluck('branch_id')->every(fn ($id) => $id === $branch1->id));

        // Even if session were tampered to TOKO-02, Kasir 1 cannot access TOKO-02 via session resolver
        $request = request();
        $request->setLaravelSession(app('session.store'));
        $request->session()->put('active_branch_id', $branch2->id);
        $request->setUserResolver(fn () => $kasir1);
        $this->assertEquals($branch1->id, BranchContext::resolveActiveBranchId($request));

        // 2. Owner switching between TOKO-01, TOKO-02, and ALL (Consolidated)
        Auth::login($owner);

        BranchContext::set($branch1->id);
        $this->assertEquals(3, FinancialAccount::query()->count());
        $this->assertTrue(FinancialAccount::query()->pluck('branch_id')->every(fn ($id) => $id === $branch1->id));

        BranchContext::set($branch2->id);
        $this->assertEquals(3, FinancialAccount::query()->count());
        $this->assertTrue(FinancialAccount::query()->pluck('branch_id')->every(fn ($id) => $id === $branch2->id));

        BranchContext::setAll();
        $this->assertEquals(6, FinancialAccount::query()->count());
    }
}
