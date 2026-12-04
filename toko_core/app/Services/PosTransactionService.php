<?php

namespace App\Services;

use App\Enums\CashCategory;
use App\Enums\CustomerTier;
use App\Enums\MovementType;
use App\Enums\UserRole;
use App\Enums\WarehouseType;
use App\Exceptions\CreditLimitExceededException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\InvalidOwnerPinException;
use App\Exceptions\MarginGuardException;
use App\Models\Customer;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\ProductOffcut;
use App\Models\ProductPrice;
use App\Models\ProductUom;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceItem;
use App\Models\SalesPayment;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use DomainException;
use Illuminate\Support\Facades\DB;

class PosTransactionService
{
    public function __construct(
        protected DocumentNumberService $documentNumberService,
        protected OffcutAllocationService $offcutAllocationService,
        protected CashLedgerService $cashLedgerService,
    ) {}

    /**
     * Save or update a HOLD (draft) cart without mutating stock, AR, or cash ledger.
     */
    public function saveHoldCart(array $payload): SalesInvoice
    {
        return DB::transaction(function () use ($payload): SalesInvoice {
            $branchId = (int) $payload['branch_id'];
            $createdBy = (int) $payload['created_by'];
            $itemsInput = $payload['items'] ?? [];

            if (empty($itemsInput)) {
                throw new DomainException('Keranjang belanja tidak boleh kosong.');
            }

            $customer = ! empty($payload['customer_id'])
                ? Customer::query()->findOrFail((int) $payload['customer_id'])
                : null;
            $contractor = ! empty($payload['contractor_id'])
                ? Customer::query()->findOrFail((int) $payload['contractor_id'])
                : null;
            $tier = $customer?->tier ?? CustomerTier::RETAIL;

            if (! empty($payload['hold_invoice_id'])) {
                /** @var SalesInvoice $invoice */
                $invoice = SalesInvoice::withoutBranchScope()
                    ->whereKey((int) $payload['hold_invoice_id'])
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($invoice->status !== 'HOLD') {
                    throw new DomainException('Hanya nota berstatus HOLD yang dapat diperbarui sebagai draft.');
                }

                $invoice->items()->delete();
            } else {
                $invoiceNumber = $this->documentNumberService->generate('HOLD', 'sales_invoices', 'invoice_number', $branchId);
                $queueNo = $this->documentNumberService->nextDailyQueueNo($branchId);

                $invoice = SalesInvoice::withoutBranchScope()->create([
                    'branch_id' => $branchId,
                    'cashier_shift_id' => $payload['cashier_shift_id'] ?? null,
                    'invoice_number' => $invoiceNumber,
                    'daily_queue_no' => $queueNo,
                    'customer_id' => $customer?->id,
                    'contractor_id' => $contractor?->id,
                    'invoice_date' => now(),
                    'due_date' => $payload['due_date'] ?? null,
                    'status' => 'HOLD',
                    'payment_status' => 'UNPAID',
                    'delivery_status' => ($payload['delivery_mode'] ?? 'IMMEDIATE') === 'PENDING' ? 'PENDING' : 'COMPLETED',
                    'notes' => $payload['notes'] ?? null,
                    'created_by' => $createdBy,
                ]);
            }

            $storeSubtotalTotal = 0.0;
            $markupTotal = 0.0;

            foreach ($itemsInput as $line) {
                $qty = round((float) $line['qty'], 4);
                $product = Product::query()->findOrFail((int) $line['product_id']);
                $uom = ProductUom::query()
                    ->where('product_id', $product->id)
                    ->whereKey((int) $line['product_uom_id'])
                    ->firstOrFail();

                $conversionRate = round((float) $uom->conversion_rate, 4);
                $baseQty = round($qty * $conversionRate, 4);

                $resolvedPrice = ProductPrice::resolveForUom($uom->id, $tier, $branchId);
                $storeUnitPrice = isset($line['store_unit_price'])
                    ? round((float) $line['store_unit_price'], 2)
                    : round((float) ($resolvedPrice?->sell_price ?? 0), 2);

                $markupUnit = $contractor !== null
                    ? round((float) ($line['contractor_markup_unit'] ?? 0), 2)
                    : 0.0;
                $printedUnitPrice = round($storeUnitPrice + $markupUnit, 2);
                $lineDiscount = round((float) ($line['discount_amount'] ?? 0), 2);

                $lineStoreSubtotal = round(($qty * $storeUnitPrice) - $lineDiscount, 2);
                $lineMarkupSubtotal = round($qty * $markupUnit, 2);
                $lineSubtotal = round($lineStoreSubtotal + $lineMarkupSubtotal, 2);
                $costSnapshot = round($baseQty * (float) $product->weighted_avg_cost, 2);

                SalesInvoiceItem::query()->create([
                    'sales_invoice_id' => $invoice->id,
                    'product_id' => $product->id,
                    'product_uom_id' => $uom->id,
                    'offcut_id' => $line['offcut_id'] ?? null,
                    'qty' => $qty,
                    'conversion_rate' => $conversionRate,
                    'base_qty' => $baseQty,
                    'delivered_base_qty' => 0.0000,
                    'store_unit_price' => $storeUnitPrice,
                    'contractor_markup_unit' => $markupUnit,
                    'printed_unit_price' => $printedUnitPrice,
                    'discount_amount' => $lineDiscount,
                    'store_subtotal' => $lineStoreSubtotal,
                    'contractor_markup_subtotal' => $lineMarkupSubtotal,
                    'subtotal' => $lineSubtotal,
                    'cost_snapshot' => $costSnapshot,
                ]);

                $storeSubtotalTotal = round($storeSubtotalTotal + $lineStoreSubtotal, 2);
                $markupTotal = round($markupTotal + $lineMarkupSubtotal, 2);
            }

            $invoiceDiscount = round((float) ($payload['discount_amount'] ?? 0), 2);
            $shippingFee = round((float) ($payload['shipping_fee'] ?? 0), 2);
            $grandTotal = round($storeSubtotalTotal + $markupTotal - $invoiceDiscount + $shippingFee, 2);

            $invoice->update([
                'customer_id' => $customer?->id,
                'contractor_id' => $contractor?->id,
                'due_date' => $payload['due_date'] ?? null,
                'store_subtotal' => $storeSubtotalTotal,
                'contractor_markup_total' => $markupTotal,
                'discount_amount' => $invoiceDiscount,
                'shipping_fee' => $shippingFee,
                'grand_total' => max(0.0, $grandTotal),
                'notes' => $payload['notes'] ?? null,
            ]);

            return $invoice->load(['items.product', 'items.productUom.unit']);
        });
    }

    /**
     * Complete a POS checkout with full ACID locking:
     * - Multi-UoM conversion & Off-Cut automation
     * - Tiered pricing & Margin Guard + Owner PIN override
     * - Contractor Up-Price separation & conditional payable credit on PAID
     * - Split payments (CASH, TRANSFER, QRIS, DEPOSIT_USE)
     * - Immediate takeaway stock deduction vs Barang Titip reservation
     * - Credit limit check & Kasbon AR update
     */
    public function checkout(array $payload): SalesInvoice
    {
        return DB::transaction(function () use ($payload): SalesInvoice {
            $branchId = (int) $payload['branch_id'];
            $createdBy = (int) $payload['created_by'];
            $shiftId = ! empty($payload['cashier_shift_id']) ? (int) $payload['cashier_shift_id'] : null;
            $deliveryMode = strtoupper((string) ($payload['delivery_mode'] ?? 'IMMEDIATE')); // IMMEDIATE | PENDING
            $isImmediateDelivery = $deliveryMode !== 'PENDING';
            $ownerPin = $payload['owner_pin'] ?? null;
            $itemsInput = $payload['items'] ?? [];

            if (empty($itemsInput)) {
                throw new DomainException('Daftar barang transaksi POS tidak boleh kosong.');
            }

            /** @var User $creator */
            $creator = User::query()->findOrFail($createdBy);
            if (! $creator->canAccessBranch($branchId)) {
                throw new DomainException('Kasir/pengguna tidak memiliki akses ke cabang ini.');
            }

            $defaultWarehouseId = ! empty($payload['warehouse_id'])
                ? (int) $payload['warehouse_id']
                : $this->resolveDefaultStorefrontWarehouseId($branchId);

            // Lock customer and contractor rows in deterministic ID order to avoid deadlocks
            $customerId = ! empty($payload['customer_id']) ? (int) $payload['customer_id'] : null;
            $contractorId = ! empty($payload['contractor_id']) ? (int) $payload['contractor_id'] : null;

            $customerIdsToLock = array_values(array_unique(array_filter([$customerId, $contractorId])));
            sort($customerIdsToLock);

            $lockedCustomers = ! empty($customerIdsToLock)
                ? Customer::query()->whereIn('id', $customerIdsToLock)->orderBy('id')->lockForUpdate()->get()->keyBy('id')
                : collect();

            /** @var Customer|null $customer */
            $customer = $customerId ? $lockedCustomers->get($customerId) : null;
            /** @var Customer|null $contractor */
            $contractor = $contractorId ? $lockedCustomers->get($contractorId) : null;

            if ($customerId && ! $customer) {
                throw new DomainException('Data pelanggan tidak ditemukan.');
            }
            if ($contractorId && ! $contractor) {
                throw new DomainException('Data pemborong/mandor tidak ditemukan.');
            }

            if (! $isImmediateDelivery && ! $customer) {
                throw new DomainException('Transaksi Barang Titip (pengiriman bertahap) wajib memilih data pelanggan.');
            }

            $tier = $customer?->tier ?? CustomerTier::RETAIL;
            $previousArSnapshot = $customer ? round((float) $customer->current_ar_balance, 2) : 0.00;
            $approvedById = null;

            // Convert HOLD invoice if resuming, else create fresh invoice number
            $invoiceNumber = $this->documentNumberService->generate('INV', 'sales_invoices', 'invoice_number', $branchId);

            if (! empty($payload['hold_invoice_id'])) {
                /** @var SalesInvoice $invoice */
                $invoice = SalesInvoice::withoutBranchScope()
                    ->whereKey((int) $payload['hold_invoice_id'])
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($invoice->status !== 'HOLD') {
                    throw new DomainException('Nota draft HOLD sudah pernah diproses atau dibatalkan.');
                }

                $invoice->items()->delete();
                $invoice->update([
                    'cashier_shift_id' => $shiftId,
                    'invoice_number' => $invoiceNumber,
                    'customer_id' => $customer?->id,
                    'contractor_id' => $contractor?->id,
                    'invoice_date' => now(),
                    'due_date' => $payload['due_date'] ?? null,
                    'previous_ar_balance' => $previousArSnapshot,
                    'status' => 'COMPLETED',
                    'delivery_status' => $isImmediateDelivery ? 'COMPLETED' : 'PENDING',
                    'notes' => $payload['notes'] ?? null,
                    'created_by' => $createdBy,
                ]);
            } else {
                $queueNo = $this->documentNumberService->nextDailyQueueNo($branchId);

                $invoice = SalesInvoice::withoutBranchScope()->create([
                    'branch_id' => $branchId,
                    'cashier_shift_id' => $shiftId,
                    'invoice_number' => $invoiceNumber,
                    'daily_queue_no' => $queueNo,
                    'customer_id' => $customer?->id,
                    'contractor_id' => $contractor?->id,
                    'invoice_date' => now(),
                    'due_date' => $payload['due_date'] ?? null,
                    'previous_ar_balance' => $previousArSnapshot,
                    'status' => 'COMPLETED',
                    'payment_status' => 'PAID',
                    'delivery_status' => $isImmediateDelivery ? 'COMPLETED' : 'PENDING',
                    'notes' => $payload['notes'] ?? null,
                    'created_by' => $createdBy,
                ]);
            }

            $storeSubtotalTotal = 0.0;
            $contractorMarkupTotal = 0.0;
            $totalMinimumMarginRevenue = 0.0;

            foreach ($itemsInput as $line) {
                $qty = round((float) $line['qty'], 4);
                if ($qty <= 0) {
                    throw new DomainException('Kuantitas barang penjualan harus lebih besar dari 0.');
                }

                $lineWarehouseId = ! empty($line['warehouse_id']) ? (int) $line['warehouse_id'] : $defaultWarehouseId;
                $this->assertWarehouseInBranch($lineWarehouseId, $branchId);

                /** @var Product $product */
                $product = Product::query()->whereKey((int) $line['product_id'])->lockForUpdate()->firstOrFail();
                /** @var ProductUom $uom */
                $uom = ProductUom::query()
                    ->where('product_id', $product->id)
                    ->whereKey((int) $line['product_uom_id'])
                    ->firstOrFail();

                $conversionRate = round((float) $uom->conversion_rate, 4);
                $baseQty = round($qty * $conversionRate, 4);

                $resolvedPrice = ProductPrice::resolveForUom($uom->id, $tier, $branchId);
                $storeUnitPrice = isset($line['store_unit_price'])
                    ? round((float) $line['store_unit_price'], 2)
                    : round((float) ($resolvedPrice?->sell_price ?? 0), 2);

                if ($storeUnitPrice <= 0 && $resolvedPrice === null && ! isset($line['store_unit_price'])) {
                    throw new DomainException("Harga jual untuk produk [{$product->name}] belum diatur.");
                }

                $minMarginPct = $resolvedPrice !== null ? (float) $resolvedPrice->min_margin_pct : 5.00;
                $unitBaseCostInUom = (float) $product->weighted_avg_cost * $conversionRate;
                $minAllowedUnitPrice = round($unitBaseCostInUom * (1 + ($minMarginPct / 100)), 2);

                $lineDiscount = round((float) ($line['discount_amount'] ?? 0), 2);
                $lineStoreSubtotal = round(($qty * $storeUnitPrice) - $lineDiscount, 2);
                $effectiveNetUnitPrice = round($lineStoreSubtotal / $qty, 2);

                if ($effectiveNetUnitPrice + 0.009 < $minAllowedUnitPrice) {
                    $approvedById = $this->resolveOwnerApproval($creator, $ownerPin, function () use (
                        $product,
                        $effectiveNetUnitPrice,
                        $minAllowedUnitPrice
                    ): never {
                        throw new MarginGuardException(
                            sprintf(
                                'Margin Guard: Harga bersih [%s] (Rp %s) di bawah batas minimum margin (Rp %s). Diperlukan PIN Owner.',
                                $product->name,
                                number_format($effectiveNetUnitPrice, 0, ',', '.'),
                                number_format($minAllowedUnitPrice, 0, ',', '.')
                            ),
                            $product->id,
                            $product->name,
                            $effectiveNetUnitPrice,
                            $minAllowedUnitPrice
                        );
                    });
                }

                $contractorMarkupUnit = $contractor !== null
                    ? round(max(0.0, (float) ($line['contractor_markup_unit'] ?? 0)), 2)
                    : 0.00;
                $printedUnitPrice = round($storeUnitPrice + $contractorMarkupUnit, 2);
                $lineMarkupSubtotal = round($qty * $contractorMarkupUnit, 2);
                $linePrintedSubtotal = round($lineStoreSubtotal + $lineMarkupSubtotal, 2);
                $costSnapshot = round($baseQty * (float) $product->weighted_avg_cost, 2);

                // Allocate Off-Cuts first if cuttable
                $allocation = $this->offcutAllocationService->allocate(
                    product: $product,
                    warehouseId: $lineWarehouseId,
                    requestedBaseQty: $baseQty,
                    isImmediateDelivery: $isImmediateDelivery,
                    sourceReference: $invoiceNumber,
                    referenceId: $invoice->id,
                    userId: $createdBy,
                    explicitOffcutId: ! empty($line['offcut_id']) ? (int) $line['offcut_id'] : null,
                );

                $stockBaseQtyNeeded = round((float) $allocation['full_stock_base_qty'], 4);

                if ($stockBaseQtyNeeded > 0) {
                    /** @var InventoryStock|null $stock */
                    $stock = InventoryStock::query()
                        ->where('product_id', $product->id)
                        ->where('warehouse_id', $lineWarehouseId)
                        ->lockForUpdate()
                        ->first();

                    $availableBase = $stock ? round((float) $stock->available_base_qty, 4) : 0.0;

                    if (! $stock || $availableBase + 0.0001 < $stockBaseQtyNeeded) {
                        throw new InsufficientStockException(
                            sprintf(
                                'Stok bebas [%s] tidak mencukupi (Tersedia: %s, Dibutuhkan: %s).',
                                $product->name,
                                number_format($availableBase, 2, ',', '.'),
                                number_format($stockBaseQtyNeeded, 2, ',', '.')
                            ),
                            $product->id,
                            $product->name,
                            $stockBaseQtyNeeded,
                            $availableBase
                        );
                    }

                    if ($isImmediateDelivery) {
                        $newBaseQty = round((float) $stock->base_qty - $stockBaseQtyNeeded, 4);
                        $stock->update([
                            'base_qty' => $newBaseQty,
                        ]);

                        StockMovement::query()->create([
                            'product_id' => $product->id,
                            'warehouse_id' => $lineWarehouseId,
                            'movement_type' => MovementType::OUT_DELIVERY,
                            'reference_type' => 'sales_invoices',
                            'reference_id' => $invoice->id,
                            'base_qty_delta' => -$stockBaseQtyNeeded,
                            'balance_after' => $newBaseQty,
                            'notes' => "Penjualan langsung POS {$invoiceNumber}",
                            'created_by' => $createdBy,
                        ]);
                    } else {
                        // Barang Titip: hold physical stock by incrementing reserved_base_qty
                        $newReserved = round((float) $stock->reserved_base_qty + $stockBaseQtyNeeded, 4);
                        $stock->update([
                            'reserved_base_qty' => $newReserved,
                        ]);
                    }
                }

                SalesInvoiceItem::query()->create([
                    'sales_invoice_id' => $invoice->id,
                    'product_id' => $product->id,
                    'product_uom_id' => $uom->id,
                    'offcut_id' => $allocation['offcut_id'],
                    'qty' => $qty,
                    'conversion_rate' => $conversionRate,
                    'base_qty' => $baseQty,
                    'delivered_base_qty' => $isImmediateDelivery ? $baseQty : 0.0000,
                    'store_unit_price' => $storeUnitPrice,
                    'contractor_markup_unit' => $contractorMarkupUnit,
                    'printed_unit_price' => $printedUnitPrice,
                    'discount_amount' => $lineDiscount,
                    'store_subtotal' => $lineStoreSubtotal,
                    'contractor_markup_subtotal' => $lineMarkupSubtotal,
                    'subtotal' => $linePrintedSubtotal,
                    'cost_snapshot' => $costSnapshot,
                ]);

                $storeSubtotalTotal = round($storeSubtotalTotal + $lineStoreSubtotal, 2);
                $contractorMarkupTotal = round($contractorMarkupTotal + $lineMarkupSubtotal, 2);
                $totalMinimumMarginRevenue = round($totalMinimumMarginRevenue + ($qty * $minAllowedUnitPrice), 2);
            }

            $invoiceDiscount = round((float) ($payload['discount_amount'] ?? 0), 2);
            $shippingFee = round((float) ($payload['shipping_fee'] ?? 0), 2);

            if (($storeSubtotalTotal - $invoiceDiscount) + 0.009 < $totalMinimumMarginRevenue && $invoiceDiscount > 0) {
                $approvedById = $this->resolveOwnerApproval($creator, $ownerPin, function () use (
                    $storeSubtotalTotal,
                    $invoiceDiscount,
                    $totalMinimumMarginRevenue
                ): never {
                    throw new MarginGuardException(
                        'Margin Guard: Diskon nota menyebabkan total omzet bersih toko jatuh di bawah batas minimum margin. Diperlukan PIN Owner.',
                        0,
                        'Diskon Nota',
                        round($storeSubtotalTotal - $invoiceDiscount, 2),
                        $totalMinimumMarginRevenue
                    );
                });
            }

            $grandTotal = round($storeSubtotalTotal + $contractorMarkupTotal - $invoiceDiscount + $shippingFee, 2);
            if ($grandTotal < 0) {
                throw new DomainException('Grand total nota tidak boleh bernilai negatif.');
            }

            // Process Split Payments (CASH, TRANSFER, QRIS, DEPOSIT_USE)
            $paymentsInput = $payload['payments'] ?? [];
            $appliedPaidTotal = 0.0;

            foreach ($paymentsInput as $payRow) {
                $rawAmount = round((float) ($payRow['amount'] ?? 0), 2);
                if ($rawAmount <= 0) {
                    continue;
                }

                $method = strtoupper((string) ($payRow['payment_method'] ?? 'CASH'));
                if (! in_array($method, ['CASH', 'TRANSFER', 'QRIS', 'DEPOSIT_USE'], true)) {
                    throw new DomainException("Metode pembayaran tidak dikenal: {$method}.");
                }

                $remainingBill = max(0.0, round($grandTotal - $appliedPaidTotal, 2));
                if ($remainingBill <= 0) {
                    break;
                }

                // If cash tendered exceeds remaining bill, cap recorded invoice payment to remaining bill (kembalian given back)
                if ($rawAmount > $remainingBill) {
                    if ($method !== 'CASH') {
                        throw new DomainException("Nominal pembayaran {$method} melebihi sisa tagihan nota.");
                    }
                    $effectiveAmount = $remainingBill;
                } else {
                    $effectiveAmount = $rawAmount;
                }

                $accountId = ! empty($payRow['financial_account_id']) ? (int) $payRow['financial_account_id'] : null;

                if ($method === 'DEPOSIT_USE') {
                    if (! $customer) {
                        throw new DomainException('Penggunaan saldo deposit wajib memilih pelanggan.');
                    }

                    $currentDeposit = round((float) $customer->deposit_balance, 2);
                    if ($currentDeposit < $effectiveAmount) {
                        throw new DomainException(
                            sprintf(
                                'Saldo deposit pelanggan [%s] tidak mencukupi (Tersedia: Rp %s).',
                                $customer->name,
                                number_format($currentDeposit, 0, ',', '.')
                            )
                        );
                    }

                    $customer->update([
                        'deposit_balance' => round($currentDeposit - $effectiveAmount, 2),
                    ]);
                    $accountId = null;
                } else {
                    if ($accountId === null) {
                        throw new DomainException("Akun keuangan tujuan wajib dipilih untuk metode pembayaran {$method}.");
                    }

                    $this->cashLedgerService->recordTransaction([
                        'branch_id' => $branchId,
                        'financial_account_id' => $accountId,
                        'cashier_shift_id' => $shiftId,
                        'transaction_type' => 'IN',
                        'category' => CashCategory::SALES_CASH,
                        'amount' => $effectiveAmount,
                        'reference_type' => 'sales_invoices',
                        'reference_id' => $invoice->id,
                        'notes' => "Pembayaran {$method} nota {$invoiceNumber}",
                        'created_by' => $createdBy,
                    ]);
                }

                SalesPayment::query()->create([
                    'sales_invoice_id' => $invoice->id,
                    'financial_account_id' => $accountId,
                    'cashier_shift_id' => $shiftId,
                    'payment_method' => $method,
                    'amount' => $effectiveAmount,
                    'reference_no' => $payRow['reference_no'] ?? null,
                    'paid_at' => now(),
                    'created_by' => $createdBy,
                ]);

                $appliedPaidTotal = round($appliedPaidTotal + $effectiveAmount, 2);
            }

            // Determine Payment Status & Kasbon AR Impact
            $unpaidArAmount = round($grandTotal - $appliedPaidTotal, 2);
            if ($unpaidArAmount <= 0.009) {
                $paymentStatus = 'PAID';
                $appliedPaidTotal = $grandTotal;
                $unpaidArAmount = 0.0;
            } else {
                if (! $customer) {
                    throw new DomainException('Transaksi kurang bayar / Kasbon wajib memilih data pelanggan terdaftar.');
                }

                $paymentStatus = $appliedPaidTotal > 0 ? 'PARTIAL' : 'UNPAID';
                $newArBalance = round((float) $customer->current_ar_balance + $unpaidArAmount, 2);
                $creditLimit = round((float) $customer->credit_limit, 2);

                if ($newArBalance > $creditLimit) {
                    $approvedById = $this->resolveOwnerApproval($creator, $ownerPin, function () use (
                        $customer,
                        $creditLimit,
                        $unpaidArAmount
                    ): never {
                        throw new CreditLimitExceededException(
                            sprintf(
                                'Plafon Kasbon pelanggan [%s] terlampaui (Limit: Rp %s, Utang Saat Ini: Rp %s, Tambahan Kasbon: Rp %s). Diperlukan PIN Owner.',
                                $customer->name,
                                number_format($creditLimit, 0, ',', '.'),
                                number_format((float) $customer->current_ar_balance, 0, ',', '.'),
                                number_format($unpaidArAmount, 0, ',', '.')
                            ),
                            $customer->id,
                            $customer->name,
                            $creditLimit,
                            (float) $customer->current_ar_balance,
                            $unpaidArAmount
                        );
                    });
                }

                $customer->update([
                    'current_ar_balance' => $newArBalance,
                ]);
            }

            // Rule #4: Contractor markup credits markup_payable_balance ONLY when payment_status = 'PAID'
            if ($paymentStatus === 'PAID' && $contractor !== null && $contractorMarkupTotal > 0) {
                $contractor->refresh();
                $contractor->update([
                    'markup_payable_balance' => round((float) $contractor->markup_payable_balance + $contractorMarkupTotal, 2),
                ]);
            }

            $invoice->update([
                'store_subtotal' => $storeSubtotalTotal,
                'contractor_markup_total' => $contractorMarkupTotal,
                'discount_amount' => $invoiceDiscount,
                'shipping_fee' => $shippingFee,
                'grand_total' => $grandTotal,
                'paid_amount' => $appliedPaidTotal,
                'payment_status' => $paymentStatus,
                'approved_by' => $approvedById,
            ]);

            return $invoice->load([
                'branch',
                'customer',
                'contractor',
                'items.product',
                'items.productUom.unit',
                'payments',
            ]);
        });
    }

    /**
     * Void a completed or held invoice (Restricted strictly to OWNER or Owner PIN authorization).
     */
    public function voidInvoice(
        int $invoiceId,
        int $actorUserId,
        ?string $ownerPin = null,
        ?string $reason = null,
        ?int $warehouseId = null,
    ): SalesInvoice {
        return DB::transaction(function () use ($invoiceId, $actorUserId, $ownerPin, $reason, $warehouseId): SalesInvoice {
            /** @var User $actor */
            $actor = User::query()->findOrFail($actorUserId);

            $approverId = $this->resolveOwnerApproval($actor, $ownerPin, function (): never {
                throw new DomainException('Hanya OWNER (atau otorisasi PIN Owner) yang dapat membatalkan (VOID) nota.');
            });

            /** @var SalesInvoice $invoice */
            $invoice = SalesInvoice::withoutBranchScope()
                ->with(['items.product', 'payments'])
                ->whereKey($invoiceId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($invoice->status === 'VOID') {
                throw new DomainException('Nota ini sudah berstatus VOID.');
            }

            if ($invoice->status === 'HOLD') {
                $invoice->update([
                    'status' => 'VOID',
                    'approved_by' => $approverId,
                    'notes' => trim(($invoice->notes ? $invoice->notes."\n" : '').'VOID: '.($reason ?: 'Dibatalkan')),
                ]);

                return $invoice;
            }

            if ($invoice->returns()->exists()) {
                throw new DomainException('Nota yang sudah memiliki riwayat retur tidak dapat di-VOID langsung.');
            }

            if ($invoice->arAllocations()->exists()) {
                throw new DomainException('Nota yang sudah memiliki alokasi cicilan AR tidak dapat di-VOID langsung.');
            }

            $targetWarehouseId = $warehouseId ?: $this->resolveDefaultStorefrontWarehouseId((int) $invoice->branch_id);

            // 1. Reverse stock / reservations / offcuts
            foreach ($invoice->items as $item) {
                $deliveredBase = round((float) $item->delivered_base_qty, 4);
                $undeliveredBase = round((float) $item->base_qty - $deliveredBase, 4);

                if ($item->offcut_id !== null) {
                    $offcut = ProductOffcut::query()->whereKey($item->offcut_id)->lockForUpdate()->first();
                    if ($offcut) {
                        $offcut->update(['status' => 'AVAILABLE']);
                    }
                    // If standard units were also part of the line beyond the offcut piece
                    $offcutLen = $offcut ? round((float) $offcut->length_base, 4) : 0.0;
                    $deliveredBase = max(0.0, round($deliveredBase - ($invoice->delivery_status === 'COMPLETED' ? $offcutLen : 0.0), 4));
                    $undeliveredBase = max(0.0, round($undeliveredBase - ($invoice->delivery_status !== 'COMPLETED' ? $offcutLen : 0.0), 4));
                }

                if ($deliveredBase > 0 || $undeliveredBase > 0) {
                    $stock = InventoryStock::query()
                        ->where('product_id', $item->product_id)
                        ->where('warehouse_id', $targetWarehouseId)
                        ->lockForUpdate()
                        ->first();

                    if ($stock) {
                        $newBase = round((float) $stock->base_qty + $deliveredBase, 4);
                        $newReserved = max(0.0, round((float) $stock->reserved_base_qty - $undeliveredBase, 4));
                        $stock->update([
                            'base_qty' => $newBase,
                            'reserved_base_qty' => $newReserved,
                        ]);

                        if ($deliveredBase > 0) {
                            StockMovement::query()->create([
                                'product_id' => $item->product_id,
                                'warehouse_id' => $targetWarehouseId,
                                'movement_type' => MovementType::IN_RETURN,
                                'reference_type' => 'sales_invoices_void',
                                'reference_id' => $invoice->id,
                                'base_qty_delta' => $deliveredBase,
                                'balance_after' => $newBase,
                                'notes' => "Pemulihan stok VOID nota {$invoice->invoice_number}",
                                'created_by' => $actorUserId,
                            ]);
                        }
                    }
                }
            }

            // 2. Reverse payments (Cash/Bank refund or Deposit restore)
            foreach ($invoice->payments as $payment) {
                $payAmount = round((float) $payment->amount, 2);
                if ($payment->payment_method === 'DEPOSIT_USE' && $invoice->customer_id) {
                    $customer = Customer::query()->whereKey($invoice->customer_id)->lockForUpdate()->firstOrFail();
                    $customer->update([
                        'deposit_balance' => round((float) $customer->deposit_balance + $payAmount, 2),
                    ]);
                } elseif ($payment->financial_account_id !== null) {
                    $this->cashLedgerService->recordTransaction([
                        'branch_id' => (int) $invoice->branch_id,
                        'financial_account_id' => (int) $payment->financial_account_id,
                        'cashier_shift_id' => $payment->cashier_shift_id,
                        'transaction_type' => 'OUT',
                        'category' => CashCategory::SALES_REFUND,
                        'amount' => $payAmount,
                        'reference_type' => 'sales_invoices_void',
                        'reference_id' => $invoice->id,
                        'notes' => "Pembatalan (VOID) pembayaran nota {$invoice->invoice_number}",
                        'created_by' => $actorUserId,
                    ]);
                }
            }

            // 3. Reverse AR balance if unpaid/partial
            $unpaidPortion = round((float) $invoice->grand_total - (float) $invoice->paid_amount, 2);
            if ($unpaidPortion > 0 && $invoice->customer_id) {
                $customer = Customer::query()->whereKey($invoice->customer_id)->lockForUpdate()->firstOrFail();
                $customer->update([
                    'current_ar_balance' => max(0.0, round((float) $customer->current_ar_balance - $unpaidPortion, 2)),
                ]);
            }

            // 4. Reverse Contractor Up-Price payable if invoice was PAID
            if ($invoice->payment_status === 'PAID' && $invoice->contractor_id && (float) $invoice->contractor_markup_total > 0) {
                $contractor = Customer::query()->whereKey($invoice->contractor_id)->lockForUpdate()->firstOrFail();
                $contractor->update([
                    'markup_payable_balance' => max(
                        0.0,
                        round((float) $contractor->markup_payable_balance - (float) $invoice->contractor_markup_total, 2)
                    ),
                ]);
            }

            $invoice->update([
                'status' => 'VOID',
                'approved_by' => $approverId,
                'notes' => trim(($invoice->notes ? $invoice->notes."\n" : '').'VOID: '.($reason ?: 'Dibatalkan Owner')),
            ]);

            return $invoice->refresh();
        });
    }

    /**
     * Discard a HOLD (draft) cart. HOLD carts never touched stock, AR or cash, so a hard delete is safe.
     */
    public function discardHoldCart(int $invoiceId, int $branchId): void
    {
        DB::transaction(function () use ($invoiceId, $branchId): void {
            /** @var SalesInvoice $invoice */
            $invoice = SalesInvoice::withoutBranchScope()
                ->whereKey($invoiceId)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $invoice->branch_id !== $branchId) {
                throw new DomainException('Keranjang HOLD berasal dari cabang lain.');
            }

            if ($invoice->status !== 'HOLD') {
                throw new DomainException('Hanya keranjang berstatus HOLD yang dapat dihapus.');
            }

            $invoice->items()->delete();
            $invoice->delete();
        });
    }

    /**
     * Increment thermal receipt print_count and stamp last_printed_at.
     * When print_count > 1, thermal formatter automatically prints "*** COPY / CETAK ULANG ***".
     */
    public function recordReceiptPrint(int $invoiceId): SalesInvoice
    {
        return DB::transaction(function () use ($invoiceId): SalesInvoice {
            /** @var SalesInvoice $invoice */
            $invoice = SalesInvoice::withoutBranchScope()
                ->whereKey($invoiceId)
                ->lockForUpdate()
                ->firstOrFail();

            $invoice->update([
                'print_count' => ((int) $invoice->print_count) + 1,
                'last_printed_at' => now(),
            ]);

            return $invoice->refresh();
        });
    }

    protected function resolveDefaultStorefrontWarehouseId(int $branchId): int
    {
        $warehouseId = Warehouse::withoutBranchScope()
            ->where('branch_id', $branchId)
            ->where('is_active', true)
            ->orderByRaw("CASE WHEN type = '".WarehouseType::STOREFRONT->value."' THEN 0 ELSE 1 END ASC")
            ->orderBy('id')
            ->value('id');

        if (! $warehouseId) {
            throw new DomainException('Cabang ini belum memiliki gudang/etalase aktif.');
        }

        return (int) $warehouseId;
    }

    protected function assertWarehouseInBranch(int $warehouseId, int $branchId): void
    {
        $exists = Warehouse::withoutBranchScope()
            ->whereKey($warehouseId)
            ->where('branch_id', $branchId)
            ->where('is_active', true)
            ->exists();

        if (! $exists) {
            throw new DomainException('Gudang yang dipilih tidak terdaftar atau tidak aktif di cabang ini.');
        }
    }

    /**
     * Validate Owner role or verify Owner PIN hash. Calls $onMissingPin if no PIN was supplied by non-Owner.
     *
     * @param  callable(): never  $onMissingPin
     */
    protected function resolveOwnerApproval(User $actor, ?string $ownerPin, callable $onMissingPin): int
    {
        if ($actor->isOwner()) {
            return (int) $actor->id;
        }

        if ($ownerPin === null || trim($ownerPin) === '') {
            $onMissingPin();
        }

        $owners = User::query()
            ->where('role', UserRole::OWNER)
            ->where('is_active', true)
            ->get();

        foreach ($owners as $owner) {
            if ($owner->verifyPin($ownerPin)) {
                return (int) $owner->id;
            }
        }

        throw new InvalidOwnerPinException('PIN Otorisasi Owner salah atau tidak valid.');
    }
}
