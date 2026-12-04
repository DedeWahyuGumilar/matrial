<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\FinancialAccount;
use App\Models\Product;
use App\Models\PurchaseReceipt;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\PosTransactionService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class Phase4OperationsAndOwnerDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_role_based_access_boundaries_across_phase4_modules(): void
    {
        $owner = User::query()->where('username', 'owner')->firstOrFail();
        $kasir = User::query()->where('username', 'kasir1')->firstOrFail();
        $gudang = User::query()->where('username', 'gudang1')->firstOrFail();
        $supir = User::query()->where('username', 'supir1')->firstOrFail();

        // Kasir cannot view Owner Profit Dashboard, Warehouse Transfer, or Supplier Receiving
        $this->actingAs($kasir)->get('/owner/dashboard')->assertForbidden();
        $this->actingAs($kasir)->get('/warehouse')->assertForbidden();
        $this->actingAs($kasir)->get('/purchases')->assertForbidden();
        $this->actingAs($kasir)->get('/shifts')->assertOk();
        $this->actingAs($kasir)->get('/receivables')->assertOk();
        $this->actingAs($kasir)->get('/deliveries')->assertOk();

        // Admin Gudang can access Purchases & Warehouse, but HPP weighted_avg_cost is strictly hidden
        $this->actingAs($gudang)->get('/owner/dashboard')->assertForbidden();
        $this->actingAs($gudang)->get('/warehouse')->assertOk();
        $this->actingAs($gudang)
            ->get('/purchases')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Purchases/Index')
                ->missing('products.0.weighted_avg_cost')
            );

        // Supir can view Deliveries, forbidden from Warehouse & POS
        $this->actingAs($supir)->get('/deliveries')->assertOk();
        $this->actingAs($supir)->get('/warehouse')->assertForbidden();
        $this->actingAs($supir)->get('/pos')->assertForbidden();

        // Owner can access everything including HPP in Purchases
        $this->actingAs($owner)
            ->get('/purchases')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Purchases/Index')
                ->has('products.0.weighted_avg_cost')
            );
    }

    public function test_partial_delivery_ar_payout_return_supplier_receiving_and_shift_close_http_flows(): void
    {
        /** @var PosTransactionService $posService */
        $posService = app(PosTransactionService::class);

        $branch1 = Branch::query()->where('code', 'TOKO-01')->firstOrFail();
        $owner = User::query()->where('username', 'owner')->firstOrFail();
        $kasir = User::query()->where('username', 'kasir1')->firstOrFail();
        $gudang = User::query()->where('username', 'gudang1')->firstOrFail();
        $supir = User::query()->where('username', 'supir1')->firstOrFail();

        $rearWh = Warehouse::withoutBranchScope()->where('code', 'T1-GDG')->firstOrFail();
        $frontWh = Warehouse::withoutBranchScope()->where('code', 'T1-ETALASE')->firstOrFail();
        $drawer = FinancialAccount::withoutBranchScope()->where('branch_id', $branch1->id)->where('account_type', 'CASH_DRAWER')->firstOrFail();
        $bank = FinancialAccount::withoutBranchScope()->where('branch_id', $branch1->id)->where('account_type', 'BANK')->firstOrFail();

        $buyer = Customer::query()->where('code', 'CUST-001')->firstOrFail();
        $contractor = Customer::query()->where('code', 'KTR-001')->firstOrFail();
        $supplier = Supplier::query()->where('code', 'SUP-001')->firstOrFail();

        $keramik = Product::query()->where('short_code', 'KRM-ML40')->firstOrFail();
        $dusUom = $keramik->uoms()->whereHas('unit', fn ($q) => $q->where('code', 'DUS'))->firstOrFail();

        // 1) Kasir opens shift
        $this->actingAs($kasir)
            ->post('/pos/shifts/open', [
                'financial_account_id' => $drawer->id,
                'opening_cash' => 1500000,
            ])
            ->assertRedirect();

        // 2) Create Kasbon + Barang Titip sale with Contractor Up-Price (10 Dus: store 58k + markup 2k = 60k -> 600k UNPAID)
        $invoice = $posService->checkout([
            'branch_id' => $branch1->id,
            'warehouse_id' => $rearWh->id,
            'customer_id' => $buyer->id,
            'contractor_id' => $contractor->id,
            'delivery_mode' => 'PENDING',
            'created_by' => $kasir->id,
            'items' => [
                [
                    'product_id' => $keramik->id,
                    'product_uom_id' => $dusUom->id,
                    'qty' => 10,
                    'store_unit_price' => 58000,
                    'contractor_markup_unit' => 2000,
                ],
            ],
            'payments' => [],
        ]);

        // 3) Admin Gudang issues Partial Surat Jalan (6 Dus) & Supir confirms DELIVERED
        $invItem = $invoice->items->first();
        $this->actingAs($gudang)
            ->post('/deliveries', [
                'sales_invoice_id' => $invoice->id,
                'warehouse_id' => $rearWh->id,
                'driver_id' => $supir->id,
                'vehicle_plate' => 'B 9124 KQA',
                'recipient_name' => 'Mandor Budi',
                'shipping_address' => 'Blok C4',
                'items' => [
                    ['sales_invoice_item_id' => $invItem->id, 'qty' => 6],
                ],
            ])
            ->assertRedirect();

        $do = DeliveryOrder::withoutBranchScope()->firstOrFail();
        $this->assertEquals('PARTIAL', $invoice->fresh()->delivery_status);

        $this->actingAs($gudang)->get("/deliveries/{$do->id}/print")->assertOk();

        $this->actingAs($supir)
            ->post("/deliveries/{$do->id}/deliver", [
                'recipient_name' => 'Mandor Budi (Diterima)',
                'notes' => 'Aman lengkap',
            ])
            ->assertRedirect();
        $this->assertEquals('DELIVERED', $do->fresh()->status);

        // 4) Kasir collects full Kasbon AR (Rp 600.000) -> unlocks Rp 20.000 Contractor Up-Price -> disburses Rp 15.000 -> processes 2 Dus Return
        $this->actingAs($kasir)
            ->post('/receivables/pay', [
                'customer_id' => $buyer->id,
                'payment_method' => 'TRANSFER',
                'financial_account_id' => $bank->id,
                'amount' => 600000,
            ])
            ->assertRedirect();

        $this->assertEquals('PAID', $invoice->fresh()->payment_status);
        $this->assertEquals(20000.00, (float) $contractor->fresh()->markup_payable_balance);

        $this->actingAs($kasir)
            ->post('/receivables/contractor-payout', [
                'contractor_id' => $contractor->id,
                'financial_account_id' => $drawer->id,
                'payment_method' => 'CASH',
                'amount' => 15000,
                'notes' => 'Cair komisi proyek',
            ])
            ->assertRedirect();
        $this->assertEquals(5000.00, (float) $contractor->fresh()->markup_payable_balance);

        // Return 2 Dus (releases 2 Dus undelivered reservation, deducts 2 * 2k = 4k from contractor markup -> 5k - 4k = 1k!)
        $this->actingAs($kasir)
            ->post('/receivables/returns', [
                'sales_invoice_id' => $invoice->id,
                'warehouse_id' => $rearWh->id,
                'settlement_type' => 'ADD_DEPOSIT',
                'items' => [
                    ['sales_invoice_item_id' => $invItem->id, 'qty' => 2, 'condition' => 'GOOD'],
                ],
            ])
            ->assertRedirect();
        $this->assertEquals(120000.00, (float) $buyer->fresh()->deposit_balance);
        $this->assertEquals(1000.00, (float) $contractor->fresh()->markup_payable_balance);

        // 5) Admin Gudang receives UNPRICED goods + unloading fee, finalizes price, transfers stock; Owner pays supplier
        $semen = Product::query()->where('short_code', 'SMN-GR40')->firstOrFail();
        $sakUom = $semen->uoms()->firstOrFail();

        $this->actingAs($gudang)
            ->post('/purchases/receipts', [
                'supplier_id' => $supplier->id,
                'warehouse_id' => $rearWh->id,
                'pricing_status' => 'UNPRICED',
                'unloading_cost' => 50000,
                'unloading_account_id' => $drawer->id,
                'items' => [
                    [
                        'product_id' => $semen->id,
                        'product_uom_id' => $sakUom->id,
                        'paid_qty' => 40,
                        'bonus_qty' => 2,
                        'rejected_qty' => 1,
                    ],
                ],
            ])
            ->assertRedirect();

        $grn = PurchaseReceipt::withoutBranchScope()->firstOrFail();
        $this->actingAs($gudang)
            ->post("/purchases/receipts/{$grn->id}/finalize-price", [
                'supplier_invoice_number' => 'INV-SUP-77',
                'items' => [
                    ['purchase_receipt_item_id' => $grn->items->first()->id, 'unit_cost' => 50000],
                ],
            ])
            ->assertRedirect();
        $this->assertEquals('PRICED', $grn->fresh()->pricing_status);

        // Admin Gudang cannot pay supplier (Owner only)
        $this->actingAs($gudang)
            ->post('/purchases/supplier-payments', [
                'supplier_id' => $supplier->id,
                'financial_account_id' => $bank->id,
                'payment_method' => 'TRANSFER',
                'amount' => 2000000,
                'allocations' => [['purchase_receipt_id' => $grn->id, 'allocated_amount' => 2000000]],
            ])
            ->assertForbidden();

        $this->actingAs($owner)
            ->post('/purchases/supplier-payments', [
                'supplier_id' => $supplier->id,
                'financial_account_id' => $bank->id,
                'payment_method' => 'TRANSFER',
                'amount' => 2000000,
                'allocations' => [['purchase_receipt_id' => $grn->id, 'allocated_amount' => 2000000]],
            ])
            ->assertRedirect();
        $this->assertEquals('PAID', $grn->fresh()->payment_status);

        // Transfer 5 Sak from T1-GDG to T1-ETALASE
        $this->actingAs($gudang)
            ->post('/warehouse/transfers', [
                'from_warehouse_id' => $rearWh->id,
                'to_warehouse_id' => $frontWh->id,
                'items' => [
                    ['product_id' => $semen->id, 'product_uom_id' => $sakUom->id, 'qty' => 5],
                ],
            ])
            ->assertRedirect();
    }

    public function test_owner_multi_branch_consolidated_and_single_branch_profit_dashboard(): void
    {
        /** @var PosTransactionService $posService */
        $posService = app(PosTransactionService::class);

        $owner = User::query()->where('username', 'owner')->firstOrFail();
        $branch1 = Branch::query()->where('code', 'TOKO-01')->firstOrFail();
        $branch2 = Branch::query()->where('code', 'TOKO-02')->firstOrFail();

        $drawer1 = FinancialAccount::withoutBranchScope()->where('branch_id', $branch1->id)->where('account_type', 'CASH_DRAWER')->firstOrFail();
        $drawer2 = FinancialAccount::withoutBranchScope()->where('branch_id', $branch2->id)->where('account_type', 'CASH_DRAWER')->firstOrFail();
        $contractor = Customer::query()->where('code', 'KTR-001')->firstOrFail();

        // Sale in Branch 1: 2 Sak Semen Tiga Roda (HPP = 58.000/sak => COGS 116.000; Store = 66.000/sak => 132.000; Markup = 4.000/sak => 8.000)
        // Branch 1 Gross Profit = 132.000 - 116.000 = 16.000
        $semen = Product::query()->where('short_code', 'SMN-TR50')->firstOrFail();
        $sakUom = $semen->uoms()->whereHas('unit', fn ($q) => $q->where('code', 'SAK'))->firstOrFail();

        $posService->checkout([
            'branch_id' => $branch1->id,
            'contractor_id' => $contractor->id,
            'created_by' => $owner->id,
            'items' => [
                [
                    'product_id' => $semen->id,
                    'product_uom_id' => $sakUom->id,
                    'qty' => 2,
                    'store_unit_price' => 66000,
                    'contractor_markup_unit' => 4000,
                ],
            ],
            'payments' => [
                ['payment_method' => 'CASH', 'financial_account_id' => $drawer1->id, 'amount' => 140000],
            ],
        ]);

        // Sale in Branch 2: 1 Sak Semen Tiga Roda (TOKO-02 override Retail = 67.000, COGS = 58.000 => Gross Profit = 9.000)
        $posService->checkout([
            'branch_id' => $branch2->id,
            'created_by' => $owner->id,
            'items' => [
                ['product_id' => $semen->id, 'product_uom_id' => $sakUom->id, 'qty' => 1],
            ],
            'payments' => [
                ['payment_method' => 'CASH', 'financial_account_id' => $drawer2->id, 'amount' => 67000],
            ],
        ]);

        // Switch Owner to ALL Consolidated Mode
        $this->actingAs($owner)
            ->post('/branch/switch', ['branch_id' => 'ALL'])
            ->assertRedirect();

        // Consolidated Store Revenue = 132.000 + 67.000 = 199.000 (Contractor 8.000 strictly excluded!)
        // Consolidated COGS = 116.000 + 58.000 = 174.000 => Net Profit = 25.000!
        $this->actingAs($owner)
            ->get('/owner/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Owner/Dashboard')
                ->where('filters.branch_id', 'ALL')
                ->has('perBranchMetrics', 2)
                ->where('totals.invoice_count', 2)
                ->where('totals.store_net_revenue', fn ($v) => (float) $v === 199000.0)
                ->where('totals.contractor_markup_billed', fn ($v) => (float) $v === 8000.0)
                ->where('totals.cogs_hpp', fn ($v) => (float) $v === 174000.0)
                ->where('totals.net_profit', fn ($v) => (float) $v === 25000.0)
            );

        // Owner records capital injection
        $this->actingAs($owner)
            ->post('/owner/capital', [
                'branch_id' => $branch1->id,
                'financial_account_id' => $drawer1->id,
                'transaction_type' => 'IN',
                'amount' => 500000,
                'notes' => 'Tambah uang kembalian receh',
            ])
            ->assertRedirect();
    }
}
