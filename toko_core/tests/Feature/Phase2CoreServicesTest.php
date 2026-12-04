<?php

namespace Tests\Feature;

use App\Enums\CashCategory;
use App\Enums\MovementType;
use App\Exceptions\CreditLimitExceededException;
use App\Exceptions\MarginGuardException;
use App\Models\Branch;
use App\Models\CashTransaction;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\ProductOffcut;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ArPaymentService;
use App\Services\CashLedgerService;
use App\Services\DeliveryOrderService;
use App\Services\PosTransactionService;
use App\Services\PurchaseReceiptService;
use App\Services\SalesReturnService;
use App\Services\StockTransferService;
use Database\Seeders\DatabaseSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Phase2CoreServicesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_cashier_shift_lifecycle_and_cash_drawer_vs_bank_isolation(): void
    {
        /** @var CashLedgerService $cashService */
        $cashService = app(CashLedgerService::class);
        /** @var PosTransactionService $posService */
        $posService = app(PosTransactionService::class);

        $branch = Branch::query()->where('code', 'TOKO-01')->firstOrFail();
        $kasir = User::query()->where('username', 'kasir1')->firstOrFail();
        $drawer = FinancialAccount::withoutBranchScope()
            ->where('branch_id', $branch->id)
            ->where('account_type', 'CASH_DRAWER')
            ->firstOrFail();
        $bank = FinancialAccount::withoutBranchScope()
            ->where('branch_id', $branch->id)
            ->where('account_type', 'BANK')
            ->firstOrFail();

        $shift = $cashService->openShift($branch->id, $kasir->id, $drawer->id, 1500000.00, 'Shift Pagi');
        $this->assertEquals('OPEN', $shift->status);
        $this->assertEquals(1500000.00, (float) $shift->expected_closing_cash);

        // Split payment POS sale: Rp 66.000 -> Rp 40.000 CASH (drawer) + Rp 26.000 QRIS (bank)
        $semen = Product::query()->where('short_code', 'SMN-TR50')->firstOrFail();
        $sakUom = $semen->uoms()->whereHas('unit', fn ($q) => $q->where('code', 'SAK'))->firstOrFail();

        $posService->checkout([
            'branch_id' => $branch->id,
            'cashier_shift_id' => $shift->id,
            'created_by' => $kasir->id,
            'items' => [
                ['product_id' => $semen->id, 'product_uom_id' => $sakUom->id, 'qty' => 1],
            ],
            'payments' => [
                ['payment_method' => 'CASH', 'financial_account_id' => $drawer->id, 'amount' => 40000],
                ['payment_method' => 'QRIS', 'financial_account_id' => $bank->id, 'amount' => 26000],
            ],
        ]);

        // Operational cash-out from drawer: Rp 15.000 bensin
        $cashService->recordOperationalExpense(
            $branch->id,
            $drawer->id,
            15000.00,
            $kasir->id,
            'Beli bensin motor kurir',
            $shift->id
        );

        $shift->refresh();
        // Drawer expected: 1.500.000 + 40.000 - 15.000 = 1.525.000 (QRIS 26.000 went to BANK, not physical drawer)
        $this->assertEquals(1525000.00, (float) $shift->expected_closing_cash);

        $closedShift = $cashService->closeShift($shift->id, 1524000.00, 'Selisih koin Rp 1.000');
        $this->assertEquals('CLOSED', $closedShift->status);
        $this->assertEquals(-1000.00, (float) $closedShift->difference_amount);
    }

    public function test_offcut_best_fit_allocation_and_new_pipe_cutting(): void
    {
        /** @var PosTransactionService $posService */
        $posService = app(PosTransactionService::class);

        $branch = Branch::query()->where('code', 'TOKO-01')->firstOrFail();
        $kasir = User::query()->where('username', 'kasir1')->firstOrFail();
        $etalase = Warehouse::withoutBranchScope()->where('code', 'T1-ETALASE')->firstOrFail();
        $drawer = FinancialAccount::withoutBranchScope()
            ->where('branch_id', $branch->id)
            ->where('account_type', 'CASH_DRAWER')
            ->firstOrFail();

        // PVC-RCK4 in T1-ETALASE has 4000cm stock (10 pipes) + offcuts 150cm and 250cm
        $pvc = Product::query()->where('short_code', 'PVC-RCK4')->firstOrFail();
        $cmUom = $pvc->uoms()->whereHas('unit', fn ($q) => $q->where('code', 'CM'))->firstOrFail();

        $offcut150 = ProductOffcut::query()
            ->where('product_id', $pvc->id)
            ->where('warehouse_id', $etalase->id)
            ->where('length_base', 150.0000)
            ->firstOrFail();

        // 1) Sell 120cm -> must pick 150cm offcut (best fit ASC), scrap 30cm (< 50cm min_usable) is discarded, stock stays 4000cm
        $inv1 = $posService->checkout([
            'branch_id' => $branch->id,
            'warehouse_id' => $etalase->id,
            'created_by' => $kasir->id,
            'items' => [
                ['product_id' => $pvc->id, 'product_uom_id' => $cmUom->id, 'qty' => 120],
            ],
            'payments' => [
                ['payment_method' => 'CASH', 'financial_account_id' => $drawer->id, 'amount' => 100000],
            ],
        ]);

        $this->assertEquals($offcut150->id, $inv1->items->first()->offcut_id);
        $this->assertEquals('SOLD', $offcut150->fresh()->status);

        $stockAfter1 = InventoryStock::query()
            ->where('product_id', $pvc->id)
            ->where('warehouse_id', $etalase->id)
            ->firstOrFail();
        $this->assertEquals(4000.0000, (float) $stockAfter1->base_qty);

        // 2) Sell 320cm -> remaining offcut is 250cm (< 320cm), so must cut 1 standard 400cm pipe (4000 -> 3600cm)
        // and store remaining 80cm (>= 50cm) as a new AVAILABLE offcut!
        $inv2 = $posService->checkout([
            'branch_id' => $branch->id,
            'warehouse_id' => $etalase->id,
            'created_by' => $kasir->id,
            'items' => [
                ['product_id' => $pvc->id, 'product_uom_id' => $cmUom->id, 'qty' => 320],
            ],
            'payments' => [
                ['payment_method' => 'CASH', 'financial_account_id' => $drawer->id, 'amount' => 250000],
            ],
        ]);

        $stockAfter2 = $stockAfter1->fresh();
        $this->assertEquals(3600.0000, (float) $stockAfter2->base_qty);

        $newRemainderOffcut = ProductOffcut::query()
            ->where('product_id', $pvc->id)
            ->where('warehouse_id', $etalase->id)
            ->where('status', 'AVAILABLE')
            ->where('length_base', 80.0000)
            ->first();
        $this->assertNotNull($newRemainderOffcut);

        $hasConversionMovement = StockMovement::query()
            ->where('product_id', $pvc->id)
            ->where('movement_type', MovementType::OFFCUT_CONVERSION->value)
            ->where('reference_id', $inv2->id)
            ->exists();
        $this->assertTrue($hasConversionMovement);
    }

    public function test_margin_guard_and_credit_limit_require_owner_pin_approval(): void
    {
        /** @var PosTransactionService $posService */
        $posService = app(PosTransactionService::class);

        $branch = Branch::query()->where('code', 'TOKO-01')->firstOrFail();
        $kasir = User::query()->where('username', 'kasir1')->firstOrFail();
        $owner = User::query()->where('username', 'owner')->firstOrFail();
        $tukang = Customer::query()->where('code', 'TKG-001')->firstOrFail(); // credit_limit = Rp 3.000.000
        $drawer = FinancialAccount::withoutBranchScope()
            ->where('branch_id', $branch->id)
            ->where('account_type', 'CASH_DRAWER')
            ->firstOrFail();

        $semen = Product::query()->where('short_code', 'SMN-TR50')->firstOrFail(); // WAC = 58.000/sak, min_margin = 5% => 60.900
        $sakUom = $semen->uoms()->whereHas('unit', fn ($q) => $q->where('code', 'SAK'))->firstOrFail();

        // 1) Below margin without Owner PIN -> throws MarginGuardException
        try {
            $posService->checkout([
                'branch_id' => $branch->id,
                'created_by' => $kasir->id,
                'items' => [
                    [
                        'product_id' => $semen->id,
                        'product_uom_id' => $sakUom->id,
                        'qty' => 1,
                        'store_unit_price' => 59000,
                    ],
                ],
                'payments' => [
                    ['payment_method' => 'CASH', 'financial_account_id' => $drawer->id, 'amount' => 59000],
                ],
            ]);
            $this->fail('Expected MarginGuardException was not thrown.');
        } catch (MarginGuardException $e) {
            $this->assertEquals($semen->id, $e->productId);
        }

        // Retry with Owner PIN '123456' -> succeeds and sets approved_by
        $approvedInvoice = $posService->checkout([
            'branch_id' => $branch->id,
            'created_by' => $kasir->id,
            'owner_pin' => '123456',
            'items' => [
                [
                    'product_id' => $semen->id,
                    'product_uom_id' => $sakUom->id,
                    'qty' => 1,
                    'store_unit_price' => 59000,
                ],
            ],
            'payments' => [
                ['payment_method' => 'CASH', 'financial_account_id' => $drawer->id, 'amount' => 59000],
            ],
        ]);
        $this->assertEquals($owner->id, $approvedInvoice->approved_by);

        // 2) Exceed credit limit from T1-GDG (60 Sak * 64.500 = 3.870.000 > 3.000.000) without PIN -> throws CreditLimitExceededException
        $rearWarehouse = Warehouse::withoutBranchScope()->where('code', 'T1-GDG')->firstOrFail();

        try {
            $posService->checkout([
                'branch_id' => $branch->id,
                'warehouse_id' => $rearWarehouse->id,
                'customer_id' => $tukang->id,
                'created_by' => $kasir->id,
                'items' => [
                    ['product_id' => $semen->id, 'product_uom_id' => $sakUom->id, 'qty' => 60],
                ],
                'payments' => [],
            ]);
            $this->fail('Expected CreditLimitExceededException was not thrown.');
        } catch (CreditLimitExceededException $e) {
            $this->assertEquals($tukang->id, $e->customerId);
        }

        // Retry exceeding credit limit WITH Owner PIN '123456' -> succeeds and stamps approved_by!
        $creditOverrideInvoice = $posService->checkout([
            'branch_id' => $branch->id,
            'warehouse_id' => $rearWarehouse->id,
            'customer_id' => $tukang->id,
            'created_by' => $kasir->id,
            'owner_pin' => '123456',
            'items' => [
                ['product_id' => $semen->id, 'product_uom_id' => $sakUom->id, 'qty' => 60],
            ],
            'payments' => [],
        ]);
        $this->assertEquals($owner->id, $creditOverrideInvoice->approved_by);
        $this->assertEquals(3870000.00, (float) $tukang->fresh()->current_ar_balance);
    }

    public function test_contractor_up_price_deferred_on_kasbon_credited_on_ar_paid_and_disbursed(): void
    {
        /** @var PosTransactionService $posService */
        $posService = app(PosTransactionService::class);
        /** @var ArPaymentService $arService */
        $arService = app(ArPaymentService::class);
        /** @var CashLedgerService $cashService */
        $cashService = app(CashLedgerService::class);

        $branch = Branch::query()->where('code', 'TOKO-01')->firstOrFail();
        $kasir = User::query()->where('username', 'kasir1')->firstOrFail();
        $buyer = Customer::query()->where('code', 'CUST-001')->firstOrFail();
        $contractor = Customer::query()->where('code', 'KTR-001')->firstOrFail();
        $drawer = FinancialAccount::withoutBranchScope()
            ->where('branch_id', $branch->id)
            ->where('account_type', 'CASH_DRAWER')
            ->firstOrFail();

        $semen = Product::query()->where('short_code', 'SMN-TR50')->firstOrFail();
        $sakUom = $semen->uoms()->whereHas('unit', fn ($q) => $q->where('code', 'SAK'))->firstOrFail();

        // Sell 10 Sak on Kasbon (UNPAID): store = 66.000, markup = 4.000, printed = 70.000
        $invoice = $posService->checkout([
            'branch_id' => $branch->id,
            'customer_id' => $buyer->id,
            'contractor_id' => $contractor->id,
            'created_by' => $kasir->id,
            'items' => [
                [
                    'product_id' => $semen->id,
                    'product_uom_id' => $sakUom->id,
                    'qty' => 10,
                    'store_unit_price' => 66000,
                    'contractor_markup_unit' => 4000,
                ],
            ],
            'payments' => [],
        ]);

        $this->assertEquals(660000.00, (float) $invoice->store_subtotal);
        $this->assertEquals(40000.00, (float) $invoice->contractor_markup_total);
        $this->assertEquals(700000.00, (float) $invoice->grand_total);
        $this->assertEquals('UNPAID', $invoice->payment_status);

        // Contractor markup_payable_balance MUST still be 0 while UNPAID
        $this->assertEquals(0.00, (float) $contractor->fresh()->markup_payable_balance);

        // Partial AR installment Rp 300.000 -> status PARTIAL -> markup still 0
        $arService->payCustomerAr([
            'branch_id' => $branch->id,
            'customer_id' => $buyer->id,
            'financial_account_id' => $drawer->id,
            'amount' => 300000,
            'payment_method' => 'CASH',
            'created_by' => $kasir->id,
        ]);
        $this->assertEquals('PARTIAL', $invoice->fresh()->payment_status);
        $this->assertEquals(0.00, (float) $contractor->fresh()->markup_payable_balance);

        // Final AR installment Rp 400.000 -> status PAID -> markup Rp 40.000 automatically unlocked!
        $arService->payCustomerAr([
            'branch_id' => $branch->id,
            'customer_id' => $buyer->id,
            'financial_account_id' => $drawer->id,
            'amount' => 400000,
            'payment_method' => 'CASH',
            'created_by' => $kasir->id,
        ]);
        $this->assertEquals('PAID', $invoice->fresh()->payment_status);
        $this->assertEquals(0.00, (float) $buyer->fresh()->current_ar_balance);
        $this->assertEquals(40000.00, (float) $contractor->fresh()->markup_payable_balance);

        // Disburse Rp 25.000 to contractor
        $payout = $cashService->payoutContractorMarkup(
            $branch->id,
            $contractor->id,
            $drawer->id,
            25000.00,
            'CASH',
            $kasir->id,
            null,
            'Cair sebagian selisih nota'
        );

        $this->assertEquals(15000.00, (float) $contractor->fresh()->markup_payable_balance);
        $this->assertTrue(
            CashTransaction::withoutBranchScope()
                ->where('category', CashCategory::CONTRACTOR_PAYOUT->value)
                ->where('reference_id', $payout->id)
                ->exists()
        );
    }

    public function test_barang_titip_partial_delivery_and_sales_return_with_markup_deduction(): void
    {
        /** @var PosTransactionService $posService */
        $posService = app(PosTransactionService::class);
        /** @var DeliveryOrderService $doService */
        $doService = app(DeliveryOrderService::class);
        /** @var SalesReturnService $returnService */
        $returnService = app(SalesReturnService::class);

        $branch = Branch::query()->where('code', 'TOKO-01')->firstOrFail();
        $kasir = User::query()->where('username', 'kasir1')->firstOrFail();
        $gudang = User::query()->where('username', 'gudang1')->firstOrFail();
        $supir = User::query()->where('username', 'supir1')->firstOrFail();
        $buyer = Customer::query()->where('code', 'CUST-001')->firstOrFail();
        $contractor = Customer::query()->where('code', 'KTR-002')->firstOrFail();
        $rearWarehouse = Warehouse::withoutBranchScope()->where('code', 'T1-GDG')->firstOrFail();
        $bank = FinancialAccount::withoutBranchScope()
            ->where('branch_id', $branch->id)
            ->where('account_type', 'BANK')
            ->firstOrFail();

        // Keramik Mulia 40x40: 1 Dus = 6 Keping; T1-GDG initial base_qty = 600 Keping (100 Dus)
        $keramik = Product::query()->where('short_code', 'KRM-ML40')->firstOrFail();
        $dusUom = $keramik->uoms()->whereHas('unit', fn ($q) => $q->where('code', 'DUS'))->firstOrFail();

        // 1) Upfront PAID Barang Titip (PENDING) for 20 Dus (120 Keping): store=58.000, markup=2.000, printed=60.000 => Rp 1.200.000
        $invoice = $posService->checkout([
            'branch_id' => $branch->id,
            'warehouse_id' => $rearWarehouse->id,
            'customer_id' => $buyer->id,
            'contractor_id' => $contractor->id,
            'delivery_mode' => 'PENDING',
            'created_by' => $kasir->id,
            'items' => [
                [
                    'product_id' => $keramik->id,
                    'product_uom_id' => $dusUom->id,
                    'qty' => 20,
                    'store_unit_price' => 58000,
                    'contractor_markup_unit' => 2000,
                ],
            ],
            'payments' => [
                ['payment_method' => 'TRANSFER', 'financial_account_id' => $bank->id, 'amount' => 1200000],
            ],
        ]);

        $this->assertEquals('PENDING', $invoice->delivery_status);
        $this->assertEquals(40000.00, (float) $contractor->fresh()->markup_payable_balance);

        $stockAfterSale = InventoryStock::query()
            ->where('product_id', $keramik->id)
            ->where('warehouse_id', $rearWarehouse->id)
            ->firstOrFail();
        $this->assertEquals(600.0000, (float) $stockAfterSale->base_qty);
        $this->assertEquals(120.0000, (float) $stockAfterSale->reserved_base_qty);
        $this->assertEquals(480.0000, (float) $stockAfterSale->available_base_qty);

        // 2) Partial Surat Jalan #1: Deliver 12 Dus (72 Keping)
        $invoiceItem = $invoice->items->first();
        $doService->createDeliveryOrder([
            'branch_id' => $branch->id,
            'sales_invoice_id' => $invoice->id,
            'warehouse_id' => $rearWarehouse->id,
            'driver_id' => $supir->id,
            'vehicle_plate' => 'B 9124 KQA',
            'created_by' => $gudang->id,
            'items' => [
                ['sales_invoice_item_id' => $invoiceItem->id, 'qty' => 12],
            ],
        ]);

        $this->assertEquals('PARTIAL', $invoice->fresh()->delivery_status);
        $stockAfterDo = $stockAfterSale->fresh();
        $this->assertEquals(528.0000, (float) $stockAfterDo->base_qty);      // 600 - 72
        $this->assertEquals(48.0000, (float) $stockAfterDo->reserved_base_qty); // 120 - 72 (8 Dus undelivered)
        $this->assertEquals(480.0000, (float) $stockAfterDo->available_base_qty);

        // 3) Sales Return of 10 Dus (60 Keping = 48 undelivered + 12 physically delivered GOOD) to ADD_DEPOSIT
        $salesReturn = $returnService->processReturn([
            'branch_id' => $branch->id,
            'sales_invoice_id' => $invoice->id,
            'warehouse_id' => $rearWarehouse->id,
            'settlement_type' => 'ADD_DEPOSIT',
            'created_by' => $kasir->id,
            'items' => [
                [
                    'sales_invoice_item_id' => $invoiceItem->id,
                    'qty' => 10,
                    'condition' => 'GOOD',
                ],
            ],
        ]);

        // 48 undelivered released from reserved_base_qty (48 -> 0), 12 physically returned added to base_qty (528 + 12 = 540)
        $stockAfterReturn = $stockAfterSale->fresh();
        $this->assertEquals(540.0000, (float) $stockAfterReturn->base_qty);
        $this->assertEquals(0.0000, (float) $stockAfterReturn->reserved_base_qty);
        $this->assertEquals(540.0000, (float) $stockAfterReturn->available_base_qty);

        // Refund = 10 * 60.000 = 600.000 into deposit; Contractor markup deducted = 10 * 2.000 = 20.000 (40.000 -> 20.000)
        $this->assertEquals(600000.00, (float) $salesReturn->total_refund_amount);
        $this->assertEquals(20000.00, (float) $salesReturn->contractor_markup_deduction);
        $this->assertEquals(600000.00, (float) $buyer->fresh()->deposit_balance);
        $this->assertEquals(20000.00, (float) $contractor->fresh()->markup_payable_balance);
        $this->assertEquals('COMPLETED', $invoice->fresh()->delivery_status);
    }

    public function test_supplier_receiving_bonus_unloading_cost_unpriced_to_priced_wac_and_void_guard(): void
    {
        /** @var PurchaseReceiptService $purchaseService */
        $purchaseService = app(PurchaseReceiptService::class);
        /** @var StockTransferService $transferService */
        $transferService = app(StockTransferService::class);
        /** @var PosTransactionService $posService */
        $posService = app(PosTransactionService::class);

        $branch = Branch::query()->where('code', 'TOKO-01')->firstOrFail();
        $kasir = User::query()->where('username', 'kasir1')->firstOrFail();
        $gudang = User::query()->where('username', 'gudang1')->firstOrFail();
        $owner = User::query()->where('username', 'owner')->firstOrFail();
        $supplier = Supplier::query()->where('code', 'SUP-001')->firstOrFail();
        $rearWh = Warehouse::withoutBranchScope()->where('code', 'T1-GDG')->firstOrFail();
        $frontWh = Warehouse::withoutBranchScope()->where('code', 'T1-ETALASE')->firstOrFail();
        $safe = FinancialAccount::withoutBranchScope()
            ->where('branch_id', $branch->id)
            ->where('account_type', 'SAFE')
            ->firstOrFail();
        $bank = FinancialAccount::withoutBranchScope()
            ->where('branch_id', $branch->id)
            ->where('account_type', 'BANK')
            ->firstOrFail();

        // Semen Gresik 40Kg: initial total stock across all 4 warehouses = 40 + 180 + 30 + 120 = 370 Sak, old WAC = 49.500
        $gresik = Product::query()->where('short_code', 'SMN-GR40')->firstOrFail();
        $sakUom = $gresik->uoms()->firstOrFail();

        // 1) Receive UNPRICED first (delivery note arrived before invoice) + Rp 150.000 unloading cost
        $receipt = $purchaseService->receiveGoods([
            'branch_id' => $branch->id,
            'supplier_id' => $supplier->id,
            'warehouse_id' => $rearWh->id,
            'pricing_status' => 'UNPRICED',
            'unloading_cost' => 150000.00,
            'unloading_account_id' => $safe->id,
            'created_by' => $gudang->id,
            'items' => [
                [
                    'product_id' => $gresik->id,
                    'product_uom_id' => $sakUom->id,
                    'paid_qty' => 100,
                    'bonus_qty' => 10,
                    'rejected_qty' => 2,
                ],
            ],
        ]);

        // Stock increased by 110 Sak (180 -> 290 in T1-GDG), WAC unchanged while UNPRICED, unloading logged
        $this->assertEquals(49500.00, (float) $gresik->fresh()->weighted_avg_cost);
        $this->assertTrue(
            CashTransaction::withoutBranchScope()
                ->where('category', CashCategory::UNLOADING_EXPENSE->value)
                ->where('reference_id', $receipt->id)
                ->where('amount', 150000.00)
                ->exists()
        );

        // 2) Finalize supplier price @ Rp 52.000/sak for the 100 paid bags (subtotal = 5.200.000)
        // Expected WAC = ((370 * 49500) + 5200000) / (370 + 110) = 23.515.000 / 480 = 48989.58
        $pricedReceipt = $purchaseService->finalizeUnpricedReceipt(
            $receipt->id,
            [
                ['purchase_receipt_item_id' => $receipt->items->first()->id, 'unit_cost' => 52000],
            ],
            'FAK-SUP-8891'
        );

        $this->assertEquals('PRICED', $pricedReceipt->pricing_status);
        $this->assertEquals(5200000.00, (float) $pricedReceipt->total_amount);
        $this->assertEquals(48989.58, (float) $gresik->fresh()->weighted_avg_cost);

        // Pay supplier invoice
        $purchaseService->paySupplier([
            'branch_id' => $branch->id,
            'supplier_id' => $supplier->id,
            'financial_account_id' => $bank->id,
            'amount' => 5200000.00,
            'payment_method' => 'TRANSFER',
            'allocations' => [
                ['purchase_receipt_id' => $pricedReceipt->id, 'allocated_amount' => 5200000.00],
            ],
            'created_by' => $owner->id,
        ]);
        $this->assertEquals('PAID', $pricedReceipt->fresh()->payment_status);

        // 3) Transfer 20 Sak from T1-GDG to T1-ETALASE
        $transfer = $transferService->transfer(
            $rearWh->id,
            $frontWh->id,
            [['product_id' => $gresik->id, 'product_uom_id' => $sakUom->id, 'qty' => 20]],
            $gudang->id,
            'Isi ulang etalase depan'
        );
        $this->assertEquals('COMPLETED', $transfer->status);

        // 4) Verify Kasir cannot VOID a completed invoice without Owner PIN
        $sale = $posService->checkout([
            'branch_id' => $branch->id,
            'warehouse_id' => $frontWh->id,
            'created_by' => $kasir->id,
            'items' => [
                ['product_id' => $gresik->id, 'product_uom_id' => $sakUom->id, 'qty' => 2],
            ],
            'payments' => [
                ['payment_method' => 'TRANSFER', 'financial_account_id' => $bank->id, 'amount' => 112000],
            ],
        ]);

        try {
            $posService->voidInvoice($sale->id, $kasir->id);
            $this->fail('Expected DomainException when Kasir attempts VOID without Owner PIN.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('OWNER', $e->getMessage());
        }

        $voided = $posService->voidInvoice($sale->id, $owner->id, null, 'Salah input pelanggan');
        $this->assertEquals('VOID', $voided->status);
    }
}
