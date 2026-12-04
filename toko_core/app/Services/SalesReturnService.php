<?php

namespace App\Services;

use App\Enums\CashCategory;
use App\Enums\MovementType;
use App\Models\Customer;
use App\Models\InventoryStock;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceItem;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\StockMovement;
use App\Models\Warehouse;
use DomainException;
use Illuminate\Support\Facades\DB;

class SalesReturnService
{
    public function __construct(
        protected DocumentNumberService $documentNumberService,
        protected CashLedgerService $cashLedgerService,
        protected DeliveryOrderService $deliveryOrderService,
    ) {}

    /**
     * Process a customer/project sales return (`sales_returns` & `sales_return_items`).
     *
     * Enforces Rule #5:
     * - Releases `reserved_base_qty` for undelivered portions of returned items.
     * - Restores physical `inventory_stocks.base_qty` (+ `IN_RETURN` ledger) when `condition = 'GOOD'` for delivered portions.
     * - Settles via `DEDUCT_AR`, `CASH_REFUND`, or `ADD_DEPOSIT`.
     * - Proportionally deducts contractor up-price markup (`contractor_markup_deduction` & `markup_payable_balance`).
     *
     * @param  array{
     *   branch_id: int,
     *   sales_invoice_id: int,
     *   warehouse_id: int,
     *   financial_account_id?: int|null,
     *   cashier_shift_id?: int|null,
     *   settlement_type: 'DEDUCT_AR'|'CASH_REFUND'|'ADD_DEPOSIT',
     *   notes?: string|null,
     *   created_by: int,
     *   items: array<int, array{
     *     sales_invoice_item_id: int,
     *     base_qty?: float|int|string,
     *     qty?: float|int|string,
     *     condition?: 'GOOD'|'DAMAGED'
     *   }>
     * }  $payload
     */
    public function processReturn(array $payload): SalesReturn
    {
        return DB::transaction(function () use ($payload): SalesReturn {
            $branchId = (int) $payload['branch_id'];
            $invoiceId = (int) $payload['sales_invoice_id'];
            $warehouseId = (int) $payload['warehouse_id'];
            $accountId = ! empty($payload['financial_account_id']) ? (int) $payload['financial_account_id'] : null;
            $shiftId = ! empty($payload['cashier_shift_id']) ? (int) $payload['cashier_shift_id'] : null;
            $settlementType = strtoupper((string) ($payload['settlement_type'] ?? 'DEDUCT_AR'));
            $createdBy = (int) $payload['created_by'];
            $itemsInput = $payload['items'] ?? [];

            if (empty($itemsInput)) {
                throw new DomainException('Daftar barang retur tidak boleh kosong.');
            }

            if (! in_array($settlementType, ['DEDUCT_AR', 'CASH_REFUND', 'ADD_DEPOSIT'], true)) {
                throw new DomainException("Tipe penyelesaian retur tidak valid: {$settlementType}.");
            }

            /** @var Warehouse $returnWarehouse */
            $returnWarehouse = Warehouse::withoutBranchScope()->findOrFail($warehouseId);
            if ((int) $returnWarehouse->branch_id !== $branchId) {
                throw new DomainException('Gudang penerimaan retur bukan milik cabang aktif.');
            }

            /** @var SalesInvoice $invoice */
            $invoice = SalesInvoice::withoutBranchScope()
                ->whereKey($invoiceId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($invoice->status !== 'COMPLETED') {
                throw new DomainException('Retur hanya dapat diproses pada nota penjualan berstatus COMPLETED.');
            }

            $customerId = $invoice->customer_id ? (int) $invoice->customer_id : null;
            $contractorId = $invoice->contractor_id ? (int) $invoice->contractor_id : null;

            if (in_array($settlementType, ['DEDUCT_AR', 'ADD_DEPOSIT'], true) && ! $customerId) {
                throw new DomainException("Penyelesaian retur {$settlementType} memerlukan data pelanggan pada nota.");
            }

            // Lock buyer & contractor in ascending ID order
            $lockIds = array_values(array_unique(array_filter([$customerId, $contractorId])));
            sort($lockIds);

            $lockedCustomers = ! empty($lockIds)
                ? Customer::query()->whereIn('id', $lockIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id')
                : collect();

            /** @var Customer|null $customer */
            $customer = $customerId ? $lockedCustomers->get($customerId) : null;
            /** @var Customer|null $contractor */
            $contractor = $contractorId ? $lockedCustomers->get($contractorId) : null;

            $branchWarehouseIds = Warehouse::withoutBranchScope()
                ->where('branch_id', (int) $invoice->branch_id)
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $returnNumber = $this->documentNumberService->generate('RET', 'sales_returns', 'return_number', $branchId);

            $salesReturn = SalesReturn::withoutBranchScope()->create([
                'branch_id' => $branchId,
                'return_number' => $returnNumber,
                'sales_invoice_id' => $invoice->id,
                'customer_id' => $customerId,
                'warehouse_id' => $warehouseId,
                'financial_account_id' => $settlementType === 'CASH_REFUND' ? $accountId : null,
                'return_date' => now(),
                'settlement_type' => $settlementType,
                'notes' => $payload['notes'] ?? null,
                'created_by' => $createdBy,
            ]);

            $totalStoreRefund = 0.0;
            $totalMarkupDeduction = 0.0;
            $totalCustomerRefund = 0.0;

            foreach ($itemsInput as $line) {
                /** @var SalesInvoiceItem $invoiceItem */
                $invoiceItem = SalesInvoiceItem::query()
                    ->with('product')
                    ->where('sales_invoice_id', $invoice->id)
                    ->whereKey((int) $line['sales_invoice_item_id'])
                    ->lockForUpdate()
                    ->firstOrFail();

                $returnBaseQty = isset($line['base_qty'])
                    ? round((float) $line['base_qty'], 4)
                    : round((float) ($line['qty'] ?? 0) * (float) $invoiceItem->conversion_rate, 4);

                if ($returnBaseQty <= 0) {
                    throw new DomainException('Kuantitas retur barang harus lebih besar dari 0.');
                }

                $condition = strtoupper((string) ($line['condition'] ?? 'GOOD'));
                if (! in_array($condition, ['GOOD', 'DAMAGED'], true)) {
                    throw new DomainException("Kondisi barang retur tidak valid: {$condition}.");
                }

                $alreadyReturnedBase = round((float) $invoiceItem->salesReturnItems()->sum('base_qty'), 4);
                $maxReturnableBase = round((float) $invoiceItem->base_qty - $alreadyReturnedBase, 4);

                if ($returnBaseQty > $maxReturnableBase + 0.0001) {
                    throw new DomainException(
                        "Kuantitas retur [{$invoiceItem->product->name}] melebihi sisa barang yang dapat diretur."
                    );
                }

                // Proportional store refund & contractor up-price deduction per base_unit
                $origBaseQty = (float) $invoiceItem->base_qty;
                $storeRefundUnitBase = round((float) $invoiceItem->store_subtotal / $origBaseQty, 2);
                $markupDeductUnitBase = round((float) $invoiceItem->contractor_markup_subtotal / $origBaseQty, 2);

                $lineStoreRefund = round(((float) $invoiceItem->store_subtotal * $returnBaseQty) / $origBaseQty, 2);
                $lineMarkupDeduction = round(((float) $invoiceItem->contractor_markup_subtotal * $returnBaseQty) / $origBaseQty, 2);
                $lineSubtotal = round($lineStoreRefund + $lineMarkupDeduction, 2);

                // Split return into undelivered reservation release vs physically delivered return
                $currentlyUndeliveredBase = max(
                    0.0,
                    round($origBaseQty - $alreadyReturnedBase - (float) $invoiceItem->delivered_base_qty, 4)
                );
                $undeliveredToRelease = min($returnBaseQty, $currentlyUndeliveredBase);
                $physicallyReturnedBase = round($returnBaseQty - $undeliveredToRelease, 4);

                if ($undeliveredToRelease > 0) {
                    $branchStocks = InventoryStock::query()
                        ->where('product_id', $invoiceItem->product_id)
                        ->whereIn('warehouse_id', $branchWarehouseIds)
                        ->orderBy('warehouse_id')
                        ->lockForUpdate()
                        ->get();

                    $remRelease = $undeliveredToRelease;
                    foreach ($branchStocks as $st) {
                        if ($remRelease <= 0) {
                            break;
                        }
                        if ((float) $st->reserved_base_qty > 0) {
                            $rel = min($remRelease, round((float) $st->reserved_base_qty, 4));
                            $st->update([
                                'reserved_base_qty' => round((float) $st->reserved_base_qty - $rel, 4),
                            ]);
                            $remRelease = round($remRelease - $rel, 4);
                        }
                    }
                }

                if ($physicallyReturnedBase > 0 && $condition === 'GOOD') {
                    /** @var InventoryStock $destStock */
                    $destStock = InventoryStock::query()->firstOrCreate(
                        ['product_id' => $invoiceItem->product_id, 'warehouse_id' => $warehouseId],
                        ['base_qty' => 0.0000, 'reserved_base_qty' => 0.0000, 'min_warehouse_qty_base' => 0.0000]
                    );

                    $destStock = InventoryStock::query()
                        ->whereKey($destStock->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    $newBaseQty = round((float) $destStock->base_qty + $physicallyReturnedBase, 4);
                    $destStock->update([
                        'base_qty' => $newBaseQty,
                    ]);

                    StockMovement::query()->create([
                        'product_id' => $invoiceItem->product_id,
                        'warehouse_id' => $warehouseId,
                        'movement_type' => MovementType::IN_RETURN,
                        'reference_type' => 'sales_returns',
                        'reference_id' => $salesReturn->id,
                        'base_qty_delta' => $physicallyReturnedBase,
                        'balance_after' => $newBaseQty,
                        'notes' => "Retur barang kondisi GOOD {$returnNumber} (Nota {$invoice->invoice_number})",
                        'created_by' => $createdBy,
                    ]);
                }

                SalesReturnItem::query()->create([
                    'sales_return_id' => $salesReturn->id,
                    'sales_invoice_item_id' => $invoiceItem->id,
                    'product_id' => $invoiceItem->product_id,
                    'base_qty' => $returnBaseQty,
                    'store_refund_unit_base' => $storeRefundUnitBase,
                    'markup_deduct_unit_base' => $markupDeductUnitBase,
                    'subtotal' => $lineSubtotal,
                    'condition' => $condition,
                ]);

                $totalStoreRefund = round($totalStoreRefund + $lineStoreRefund, 2);
                $totalMarkupDeduction = round($totalMarkupDeduction + $lineMarkupDeduction, 2);
                $totalCustomerRefund = round($totalCustomerRefund + $lineSubtotal, 2);
            }

            $salesReturn->update([
                'store_refund_amount' => $totalStoreRefund,
                'contractor_markup_deduction' => $totalMarkupDeduction,
                'total_refund_amount' => $totalCustomerRefund,
            ]);

            $wasInvoicePaidBefore = $invoice->payment_status === 'PAID';

            // Settlement Handling
            if ($settlementType === 'DEDUCT_AR') {
                $currentAr = round((float) $customer->current_ar_balance, 2);
                if ($totalCustomerRefund > $currentAr + 0.009) {
                    throw new DomainException(
                        sprintf(
                            'Nilai retur (Rp %s) melebihi sisa kasbon aktif pelanggan (Rp %s). Gunakan ADD_DEPOSIT atau CASH_REFUND.',
                            number_format($totalCustomerRefund, 0, ',', '.'),
                            number_format($currentAr, 0, ',', '.')
                        )
                    );
                }

                $customer->update([
                    'current_ar_balance' => max(0.0, round($currentAr - $totalCustomerRefund, 2)),
                ]);

                // Re-evaluate invoice payment_status if return cleared remaining unpaid portion
                $totalArDeductedReturns = (float) $invoice->returns()
                    ->where('settlement_type', 'DEDUCT_AR')
                    ->sum('total_refund_amount');
                $effectiveInvoiceBill = max(0.0, round((float) $invoice->grand_total - $totalArDeductedReturns, 2));

                if (! $wasInvoicePaidBefore && (float) $invoice->paid_amount + 0.009 >= $effectiveInvoiceBill) {
                    $invoice->update(['payment_status' => 'PAID']);

                    // If invoice transitioned to PAID because remaining balance was returned, credit remaining net markup
                    if ($contractor !== null && (float) $invoice->contractor_markup_total > 0) {
                        $allMarkupDeductions = (float) $invoice->returns()->sum('contractor_markup_deduction');
                        $netRemainingMarkup = max(0.0, round((float) $invoice->contractor_markup_total - $allMarkupDeductions, 2));

                        if ($netRemainingMarkup > 0) {
                            $contractor->refresh();
                            $contractor->update([
                                'markup_payable_balance' => round((float) $contractor->markup_payable_balance + $netRemainingMarkup, 2),
                            ]);
                        }
                    }
                }
            } elseif ($settlementType === 'CASH_REFUND') {
                if ($accountId === null) {
                    throw new DomainException('Akun kas/rekening wajib dipilih untuk pengembalian tunai (CASH_REFUND).');
                }

                $this->cashLedgerService->recordTransaction([
                    'branch_id' => $branchId,
                    'financial_account_id' => $accountId,
                    'cashier_shift_id' => $shiftId,
                    'transaction_type' => 'OUT',
                    'category' => CashCategory::SALES_REFUND,
                    'amount' => $totalCustomerRefund,
                    'reference_type' => 'sales_returns',
                    'reference_id' => $salesReturn->id,
                    'notes' => "Pengembalian tunai retur {$returnNumber} (Nota {$invoice->invoice_number})",
                    'created_by' => $createdBy,
                ]);
            } elseif ($settlementType === 'ADD_DEPOSIT') {
                $customer->update([
                    'deposit_balance' => round((float) $customer->deposit_balance + $totalCustomerRefund, 2),
                ]);
            }

            // Proportional Contractor Markup Deduction when invoice was ALREADY PAID
            if ($wasInvoicePaidBefore && $contractor !== null && $totalMarkupDeduction > 0) {
                $contractor->refresh();
                $contractor->update([
                    'markup_payable_balance' => max(0.0, round((float) $contractor->markup_payable_balance - $totalMarkupDeduction, 2)),
                ]);
            }

            $this->deliveryOrderService->refreshInvoiceDeliveryStatus($invoice);

            return $salesReturn->load(['items.product', 'salesInvoice', 'customer']);
        });
    }
}
