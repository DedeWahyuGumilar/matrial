<?php

namespace App\Services;

use App\Enums\CashCategory;
use App\Enums\MovementType;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\ProductUom;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseReceiptItem;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\SupplierPaymentAllocation;
use App\Models\Warehouse;
use DomainException;
use Illuminate\Support\Facades\DB;

class PurchaseReceiptService
{
    public function __construct(
        protected DocumentNumberService $documentNumberService,
        protected CashLedgerService $cashLedgerService,
    ) {}

    /**
     * Create a Supplier Purchase Order (PO).
     *
     * @param  array{
     *   branch_id: int,
     *   supplier_id: int,
     *   order_date?: string,
     *   status?: 'DRAFT'|'SENT',
     *   notes?: string|null,
     *   created_by: int,
     *   items: array<int, array{product_id: int, product_uom_id: int, ordered_qty: float|int|string, estimated_unit_cost?: float|int|string}>
     * }  $payload
     */
    public function createPurchaseOrder(array $payload): PurchaseOrder
    {
        return DB::transaction(function () use ($payload): PurchaseOrder {
            $branchId = (int) $payload['branch_id'];
            $itemsInput = $payload['items'] ?? [];

            if (empty($itemsInput)) {
                throw new DomainException('Daftar barang Purchase Order tidak boleh kosong.');
            }

            $poNumber = $this->documentNumberService->generate('PO', 'purchase_orders', 'po_number', $branchId);

            $po = PurchaseOrder::withoutBranchScope()->create([
                'branch_id' => $branchId,
                'po_number' => $poNumber,
                'supplier_id' => (int) $payload['supplier_id'],
                'order_date' => $payload['order_date'] ?? now()->toDateString(),
                'status' => $payload['status'] ?? 'SENT',
                'notes' => $payload['notes'] ?? null,
                'created_by' => (int) $payload['created_by'],
            ]);

            foreach ($itemsInput as $line) {
                $orderedQty = round((float) $line['ordered_qty'], 4);
                if ($orderedQty <= 0) {
                    throw new DomainException('Kuantitas pesanan PO harus lebih besar dari 0.');
                }

                PurchaseOrderItem::query()->create([
                    'purchase_order_id' => $po->id,
                    'product_id' => (int) $line['product_id'],
                    'product_uom_id' => (int) $line['product_uom_id'],
                    'ordered_qty' => $orderedQty,
                    'estimated_unit_cost' => round((float) ($line['estimated_unit_cost'] ?? 0), 2),
                ]);
            }

            return $po->load(['items.product', 'items.productUom.unit', 'supplier']);
        });
    }

    /**
     * Receive goods from a supplier (`purchase_receipts` & `purchase_receipt_items`).
     *
     * Enforces Rule #6:
     * - Supports `UNPRICED` (delivery note arrives before price invoice) vs `PRICED`.
     * - Tracks `paid_qty`, `bonus_qty` (free supplier bonus items), and `rejected_qty`.
     * - Recalculates `products.weighted_avg_cost` automatically on `PRICED` receipt:
     *   `((old_total_qty * old_wac) + receipt_subtotal) / (old_total_qty + total_base_qty_in)`.
     * - Logs `unloading_cost` (upah kuli bongkar) directly into `cash_transactions`.
     *
     * @param  array{
     *   branch_id: int,
     *   supplier_id: int,
     *   warehouse_id: int,
     *   purchase_order_id?: int|null,
     *   supplier_invoice_number?: string|null,
     *   due_date?: string|null,
     *   pricing_status?: 'PRICED'|'UNPRICED',
     *   unloading_cost?: float|int|string,
     *   unloading_account_id?: int|null,
     *   cashier_shift_id?: int|null,
     *   notes?: string|null,
     *   created_by: int,
     *   items: array<int, array{
     *     product_id: int,
     *     product_uom_id: int,
     *     paid_qty: float|int|string,
     *     bonus_qty?: float|int|string,
     *     rejected_qty?: float|int|string,
     *     unit_cost?: float|int|string
     *   }>
     * }  $payload
     */
    public function receiveGoods(array $payload): PurchaseReceipt
    {
        return DB::transaction(function () use ($payload): PurchaseReceipt {
            $branchId = (int) $payload['branch_id'];
            $supplierId = (int) $payload['supplier_id'];
            $warehouseId = (int) $payload['warehouse_id'];
            $poId = ! empty($payload['purchase_order_id']) ? (int) $payload['purchase_order_id'] : null;
            $pricingStatus = strtoupper((string) ($payload['pricing_status'] ?? 'PRICED'));
            $unloadingCost = round((float) ($payload['unloading_cost'] ?? 0), 2);
            $unloadingAccountId = ! empty($payload['unloading_account_id']) ? (int) $payload['unloading_account_id'] : null;
            $shiftId = ! empty($payload['cashier_shift_id']) ? (int) $payload['cashier_shift_id'] : null;
            $createdBy = (int) $payload['created_by'];
            $itemsInput = $payload['items'] ?? [];

            if (empty($itemsInput)) {
                throw new DomainException('Daftar barang penerimaan supplier tidak boleh kosong.');
            }

            if (! in_array($pricingStatus, ['PRICED', 'UNPRICED'], true)) {
                throw new DomainException("Status harga penerimaan tidak valid: {$pricingStatus}.");
            }

            if ($unloadingCost > 0 && $unloadingAccountId === null) {
                throw new DomainException('Akun kas pembayar upah kuli bongkar wajib dipilih jika ada biaya bongkar.');
            }

            /** @var Warehouse $warehouse */
            $warehouse = Warehouse::withoutBranchScope()->findOrFail($warehouseId);
            if ((int) $warehouse->branch_id !== $branchId) {
                throw new DomainException('Gudang penerima bukan milik cabang aktif.');
            }

            /** @var Supplier $supplier */
            $supplier = Supplier::query()->findOrFail($supplierId);
            $dueDate = $payload['due_date']
                ?? ($supplier->default_payment_terms_days > 0
                    ? now()->addDays($supplier->default_payment_terms_days)->toDateString()
                    : now()->toDateString());

            $receiptNumber = $this->documentNumberService->generate('GRN', 'purchase_receipts', 'receipt_number', $branchId);

            $receipt = PurchaseReceipt::withoutBranchScope()->create([
                'branch_id' => $branchId,
                'receipt_number' => $receiptNumber,
                'supplier_invoice_number' => $payload['supplier_invoice_number'] ?? null,
                'purchase_order_id' => $poId,
                'supplier_id' => $supplier->id,
                'warehouse_id' => $warehouseId,
                'receipt_date' => now(),
                'due_date' => $dueDate,
                'pricing_status' => $pricingStatus,
                'unloading_cost' => $unloadingCost,
                'unloading_account_id' => $unloadingCost > 0 ? $unloadingAccountId : null,
                'total_amount' => 0.00,
                'paid_amount' => 0.00,
                'payment_status' => 'UNPAID',
                'notes' => $payload['notes'] ?? null,
                'created_by' => $createdBy,
            ]);

            $receiptTotalAmount = 0.0;

            foreach ($itemsInput as $line) {
                $paidQty = round((float) ($line['paid_qty'] ?? 0), 4);
                $bonusQty = round((float) ($line['bonus_qty'] ?? 0), 4);
                $rejectedQty = round((float) ($line['rejected_qty'] ?? 0), 4);

                if ($paidQty < 0 || $bonusQty < 0 || $rejectedQty < 0) {
                    throw new DomainException('Kuantitas penerimaan tidak boleh negatif.');
                }

                if (($paidQty + $bonusQty) <= 0) {
                    throw new DomainException('Total kuantitas diterima (berbayar + bonus) harus lebih dari 0.');
                }

                /** @var Product $product */
                $product = Product::query()->whereKey((int) $line['product_id'])->lockForUpdate()->firstOrFail();
                /** @var ProductUom $uom */
                $uom = ProductUom::query()
                    ->where('product_id', $product->id)
                    ->whereKey((int) $line['product_uom_id'])
                    ->firstOrFail();

                $conversionRate = round((float) $uom->conversion_rate, 4);
                $totalBaseQtyIn = round(($paidQty + $bonusQty) * $conversionRate, 4);

                $unitCost = $pricingStatus === 'PRICED'
                    ? round((float) ($line['unit_cost'] ?? 0), 2)
                    : 0.00;

                if ($pricingStatus === 'PRICED' && $paidQty > 0 && $unitCost <= 0) {
                    throw new DomainException("Harga beli satuan [{$product->name}] wajib diisi untuk penerimaan berstatus PRICED.");
                }

                $lineSubtotal = $pricingStatus === 'PRICED'
                    ? round($paidQty * $unitCost, 2)
                    : 0.00;

                // Lock all warehouse stock rows for this product to compute exact old_total_qty before mutation
                $existingStocks = InventoryStock::query()
                    ->where('product_id', $product->id)
                    ->orderBy('warehouse_id')
                    ->lockForUpdate()
                    ->get();

                $oldTotalQty = round((float) $existingStocks->sum('base_qty'), 4);
                $oldWac = round((float) $product->weighted_avg_cost, 2);

                if ($pricingStatus === 'PRICED' && ($oldTotalQty + $totalBaseQtyIn) > 0) {
                    $newWac = round(
                        (($oldTotalQty * $oldWac) + $lineSubtotal) / ($oldTotalQty + $totalBaseQtyIn),
                        2
                    );
                    $product->update([
                        'weighted_avg_cost' => $newWac,
                    ]);
                }

                // Add accepted physical stock (paid_qty + bonus_qty) to destination warehouse
                /** @var InventoryStock|null $destStock */
                $destStock = $existingStocks->firstWhere('warehouse_id', $warehouseId);
                if (! $destStock) {
                    $destStock = InventoryStock::query()->create([
                        'product_id' => $product->id,
                        'warehouse_id' => $warehouseId,
                        'base_qty' => $totalBaseQtyIn,
                        'reserved_base_qty' => 0.0000,
                        'min_warehouse_qty_base' => 0.0000,
                    ]);
                    $newWarehouseBalance = $totalBaseQtyIn;
                } else {
                    $newWarehouseBalance = round((float) $destStock->base_qty + $totalBaseQtyIn, 4);
                    $destStock->update([
                        'base_qty' => $newWarehouseBalance,
                    ]);
                }

                PurchaseReceiptItem::query()->create([
                    'purchase_receipt_id' => $receipt->id,
                    'product_id' => $product->id,
                    'product_uom_id' => $uom->id,
                    'paid_qty' => $paidQty,
                    'bonus_qty' => $bonusQty,
                    'rejected_qty' => $rejectedQty,
                    'conversion_rate' => $conversionRate,
                    'total_base_qty_in' => $totalBaseQtyIn,
                    'unit_cost' => $unitCost,
                    'subtotal' => $lineSubtotal,
                ]);

                StockMovement::query()->create([
                    'product_id' => $product->id,
                    'warehouse_id' => $warehouseId,
                    'movement_type' => MovementType::IN_PURCHASE,
                    'reference_type' => 'purchase_receipts',
                    'reference_id' => $receipt->id,
                    'base_qty_delta' => $totalBaseQtyIn,
                    'balance_after' => $newWarehouseBalance,
                    'notes' => sprintf(
                        'Penerimaan %s (Bayar: %s, Bonus: %s, Tolak: %s)',
                        $receiptNumber,
                        rtrim(rtrim(number_format($paidQty, 4, '.', ''), '0'), '.'),
                        rtrim(rtrim(number_format($bonusQty, 4, '.', ''), '0'), '.'),
                        rtrim(rtrim(number_format($rejectedQty, 4, '.', ''), '0'), '.')
                    ),
                    'created_by' => $createdBy,
                ]);

                $receiptTotalAmount = round($receiptTotalAmount + $lineSubtotal, 2);
            }

            $receipt->update([
                'total_amount' => $receiptTotalAmount,
                'payment_status' => ($pricingStatus === 'PRICED' && $receiptTotalAmount <= 0) ? 'PAID' : 'UNPAID',
            ]);

            // Log unloading_cost (upah kuli bongkar) directly into cash_transactions
            if ($unloadingCost > 0 && $unloadingAccountId !== null) {
                $this->cashLedgerService->recordTransaction([
                    'branch_id' => $branchId,
                    'financial_account_id' => $unloadingAccountId,
                    'cashier_shift_id' => $shiftId,
                    'transaction_type' => 'OUT',
                    'category' => CashCategory::UNLOADING_EXPENSE,
                    'amount' => $unloadingCost,
                    'reference_type' => 'purchase_receipts',
                    'reference_id' => $receipt->id,
                    'notes' => "Upah kuli bongkar penerimaan {$receiptNumber} ({$supplier->name})",
                    'created_by' => $createdBy,
                ]);
            }

            if ($poId !== null) {
                $this->refreshPurchaseOrderStatus($poId);
            }

            return $receipt->load(['items.product', 'items.productUom.unit', 'supplier', 'warehouse']);
        });
    }

    /**
     * Finalize supplier prices for a previously UNPRICED receipt (nota harga menyusul) and recalculate WAC.
     *
     * @param  array<int, array{purchase_receipt_item_id: int, unit_cost: float|int|string}>  $itemPrices
     */
    public function finalizeUnpricedReceipt(
        int $purchaseReceiptId,
        array $itemPrices,
        ?string $supplierInvoiceNumber = null,
        ?string $dueDate = null,
    ): PurchaseReceipt {
        return DB::transaction(function () use (
            $purchaseReceiptId,
            $itemPrices,
            $supplierInvoiceNumber,
            $dueDate
        ): PurchaseReceipt {
            /** @var PurchaseReceipt $receipt */
            $receipt = PurchaseReceipt::withoutBranchScope()
                ->whereKey($purchaseReceiptId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($receipt->pricing_status !== 'UNPRICED') {
                throw new DomainException('Penerimaan barang ini sudah berstatus PRICED.');
            }

            $pricesByItemId = collect($itemPrices)->keyBy(fn ($r) => (int) $r['purchase_receipt_item_id']);
            $receiptItems = $receipt->items()->lockForUpdate()->get();

            $totalAmount = 0.0;

            foreach ($receiptItems as $rItem) {
                if (! $pricesByItemId->has($rItem->id)) {
                    throw new DomainException("Harga beli untuk item penerimaan #{$rItem->id} belum diisi.");
                }

                $unitCost = round((float) $pricesByItemId[$rItem->id]['unit_cost'], 2);
                if ((float) $rItem->paid_qty > 0 && $unitCost <= 0) {
                    throw new DomainException('Harga beli satuan wajib lebih besar dari Rp 0.');
                }

                $lineSubtotal = round((float) $rItem->paid_qty * $unitCost, 2);
                $totalBaseQtyIn = round((float) $rItem->total_base_qty_in, 4);

                /** @var Product $product */
                $product = Product::query()->whereKey($rItem->product_id)->lockForUpdate()->firstOrFail();
                $currentTotalStock = round(
                    (float) InventoryStock::query()->where('product_id', $product->id)->lockForUpdate()->sum('base_qty'),
                    4
                );

                // Reconstruct pre-receipt stock quantity to apply Weighted Average Cost formula accurately
                $oldTotalQty = max(0.0, round($currentTotalStock - $totalBaseQtyIn, 4));
                $oldWac = round((float) $product->weighted_avg_cost, 2);

                if (($oldTotalQty + $totalBaseQtyIn) > 0) {
                    $newWac = round(
                        (($oldTotalQty * $oldWac) + $lineSubtotal) / ($oldTotalQty + $totalBaseQtyIn),
                        2
                    );
                    $product->update([
                        'weighted_avg_cost' => $newWac,
                    ]);
                }

                $rItem->update([
                    'unit_cost' => $unitCost,
                    'subtotal' => $lineSubtotal,
                ]);

                $totalAmount = round($totalAmount + $lineSubtotal, 2);
            }

            $receipt->update([
                'pricing_status' => 'PRICED',
                'supplier_invoice_number' => $supplierInvoiceNumber ?: $receipt->supplier_invoice_number,
                'due_date' => $dueDate ?: $receipt->due_date,
                'total_amount' => $totalAmount,
                'payment_status' => $totalAmount <= 0 ? 'PAID' : 'UNPAID',
            ]);

            return $receipt->load(['items.product', 'items.productUom.unit']);
        });
    }

    /**
     * Pay one or more priced supplier purchase receipts (`supplier_payments` & `supplier_payment_allocations`).
     *
     * @param  array{
     *   branch_id: int,
     *   supplier_id: int,
     *   financial_account_id: int,
     *   amount: float|int|string,
     *   payment_method: 'CASH'|'TRANSFER'|'GIRO',
     *   reference_no?: string|null,
     *   notes?: string|null,
     *   allocations: array<int, array{purchase_receipt_id: int, allocated_amount: float|int|string}>,
     *   created_by: int
     * }  $payload
     */
    public function paySupplier(array $payload): SupplierPayment
    {
        return DB::transaction(function () use ($payload): SupplierPayment {
            $branchId = (int) $payload['branch_id'];
            $supplierId = (int) $payload['supplier_id'];
            $accountId = (int) $payload['financial_account_id'];
            $amount = round((float) $payload['amount'], 2);
            $method = strtoupper((string) ($payload['payment_method'] ?? 'TRANSFER'));
            $createdBy = (int) $payload['created_by'];
            $allocationsInput = $payload['allocations'] ?? [];

            if ($amount <= 0 || empty($allocationsInput)) {
                throw new DomainException('Nominal pembayaran dan alokasi faktur supplier wajib diisi.');
            }

            $sumAllocated = 0.0;
            $receiptIds = array_map(fn ($r) => (int) $r['purchase_receipt_id'], $allocationsInput);
            sort($receiptIds);

            $lockedReceipts = PurchaseReceipt::withoutBranchScope()
                ->whereIn('id', $receiptIds)
                ->where('supplier_id', $supplierId)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($allocationsInput as $alloc) {
                $rId = (int) $alloc['purchase_receipt_id'];
                $allocAmt = round((float) $alloc['allocated_amount'], 2);
                /** @var PurchaseReceipt|null $receipt */
                $receipt = $lockedReceipts->get($rId);

                if (! $receipt) {
                    throw new DomainException("Faktur penerimaan #{$rId} tidak ditemukan untuk supplier ini.");
                }

                if ($receipt->pricing_status !== 'PRICED') {
                    throw new DomainException("Faktur {$receipt->receipt_number} masih UNPRICED dan belum dapat dibayar.");
                }

                $remaining = $receipt->remainingBalance();
                if ($allocAmt > $remaining + 0.009) {
                    throw new DomainException("Alokasi pembayaran melebihi sisa utang faktur {$receipt->receipt_number}.");
                }

                $sumAllocated = round($sumAllocated + $allocAmt, 2);
            }

            if (abs($sumAllocated - $amount) >= 0.01) {
                throw new DomainException('Total alokasi faktur harus sama dengan nominal pembayaran supplier.');
            }

            $paymentNumber = $this->documentNumberService->generate('SUPP', 'supplier_payments', 'payment_number', $branchId);

            $payment = SupplierPayment::withoutBranchScope()->create([
                'branch_id' => $branchId,
                'payment_number' => $paymentNumber,
                'supplier_id' => $supplierId,
                'financial_account_id' => $accountId,
                'payment_date' => now(),
                'amount' => $amount,
                'payment_method' => $method,
                'reference_no' => $payload['reference_no'] ?? null,
                'notes' => $payload['notes'] ?? null,
                'created_by' => $createdBy,
            ]);

            foreach ($allocationsInput as $alloc) {
                $rId = (int) $alloc['purchase_receipt_id'];
                $allocAmt = round((float) $alloc['allocated_amount'], 2);
                /** @var PurchaseReceipt $receipt */
                $receipt = $lockedReceipts->get($rId);

                SupplierPaymentAllocation::query()->create([
                    'supplier_payment_id' => $payment->id,
                    'purchase_receipt_id' => $receipt->id,
                    'allocated_amount' => $allocAmt,
                ]);

                $newPaid = round((float) $receipt->paid_amount + $allocAmt, 2);
                $status = ($newPaid + 0.009 >= (float) $receipt->total_amount) ? 'PAID' : 'PARTIAL';

                $receipt->update([
                    'paid_amount' => $newPaid,
                    'payment_status' => $status,
                ]);
            }

            $this->cashLedgerService->recordTransaction([
                'branch_id' => $branchId,
                'financial_account_id' => $accountId,
                'cashier_shift_id' => null,
                'transaction_type' => 'OUT',
                'category' => CashCategory::SUPPLIER_PAYMENT,
                'amount' => $amount,
                'reference_type' => 'supplier_payments',
                'reference_id' => $payment->id,
                'notes' => $payload['notes'] ?? "Pembayaran utang supplier ({$paymentNumber})",
                'created_by' => $createdBy,
            ]);

            return $payment->load(['allocations.purchaseReceipt', 'supplier']);
        });
    }

    protected function refreshPurchaseOrderStatus(int $poId): void
    {
        /** @var PurchaseOrder|null $po */
        $po = PurchaseOrder::withoutBranchScope()->with('items')->whereKey($poId)->lockForUpdate()->first();
        if (! $po || $po->status === 'CANCELLED') {
            return;
        }

        $receiptIds = PurchaseReceipt::withoutBranchScope()
            ->where('purchase_order_id', $po->id)
            ->pluck('id');

        if ($receiptIds->isEmpty()) {
            return;
        }

        $allFulfilled = true;
        foreach ($po->items as $poItem) {
            $receivedQtyInOrderUom = PurchaseReceiptItem::query()
                ->whereIn('purchase_receipt_id', $receiptIds)
                ->where('product_id', $poItem->product_id)
                ->where('product_uom_id', $poItem->product_uom_id)
                ->selectRaw('COALESCE(SUM(paid_qty + bonus_qty), 0) as total_qty')
                ->value('total_qty');

            if ((float) $receivedQtyInOrderUom + 0.0001 < (float) $poItem->ordered_qty) {
                $allFulfilled = false;
                break;
            }
        }

        $po->update([
            'status' => $allFulfilled ? 'COMPLETED' : 'PARTIAL_RECEIVED',
        ]);
    }
}
