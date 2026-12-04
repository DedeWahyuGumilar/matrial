<?php

namespace App\Services;

use App\Enums\MovementType;
use App\Exceptions\InsufficientStockException;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\InventoryStock;
use App\Models\ProductOffcut;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceItem;
use App\Models\StockMovement;
use App\Models\Warehouse;
use DomainException;
use Illuminate\Support\Facades\DB;

class DeliveryOrderService
{
    public function __construct(
        protected DocumentNumberService $documentNumberService,
    ) {}

    /**
     * Issue a partial or full Surat Jalan (Delivery Order) against a Barang Titip / PENDING invoice.
     * Atomically deducts both physical `base_qty` and `reserved_base_qty`, and logs `OUT_DELIVERY`.
     *
     * @param  array{
     *   branch_id: int,
     *   sales_invoice_id: int,
     *   warehouse_id: int,
     *   driver_id?: int|null,
     *   vehicle_plate?: string|null,
     *   shipping_address?: string|null,
     *   recipient_name?: string|null,
     *   status?: 'DRAFT'|'SHIPPED'|'DELIVERED',
     *   notes?: string|null,
     *   created_by: int,
     *   items: array<int, array{sales_invoice_item_id: int, qty: float|int|string}>
     * }  $payload
     */
    public function createDeliveryOrder(array $payload): DeliveryOrder
    {
        return DB::transaction(function () use ($payload): DeliveryOrder {
            $branchId = (int) $payload['branch_id'];
            $invoiceId = (int) $payload['sales_invoice_id'];
            $warehouseId = (int) $payload['warehouse_id'];
            $createdBy = (int) $payload['created_by'];
            $status = strtoupper((string) ($payload['status'] ?? 'SHIPPED'));
            $itemsInput = $payload['items'] ?? [];

            if (empty($itemsInput)) {
                throw new DomainException('Daftar barang Surat Jalan tidak boleh kosong.');
            }

            if (! in_array($status, ['DRAFT', 'SHIPPED', 'DELIVERED'], true)) {
                throw new DomainException("Status Surat Jalan tidak valid: {$status}.");
            }

            /** @var Warehouse $shippingWarehouse */
            $shippingWarehouse = Warehouse::withoutBranchScope()->findOrFail($warehouseId);
            if ((int) $shippingWarehouse->branch_id !== $branchId || ! $shippingWarehouse->is_active) {
                throw new DomainException('Gudang pengiriman tidak aktif atau bukan milik cabang ini.');
            }

            /** @var SalesInvoice $invoice */
            $invoice = SalesInvoice::withoutBranchScope()
                ->whereKey($invoiceId)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $invoice->branch_id !== $branchId) {
                throw new DomainException('Nota penjualan berasal dari cabang yang berbeda.');
            }

            if ($invoice->status !== 'COMPLETED') {
                throw new DomainException('Surat Jalan hanya dapat diterbitkan untuk nota berstatus COMPLETED.');
            }

            if ($invoice->delivery_status === 'COMPLETED') {
                throw new DomainException('Seluruh barang pada nota ini sudah selesai dikirim.');
            }

            $branchWarehouseIds = Warehouse::withoutBranchScope()
                ->where('branch_id', $branchId)
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $doNumber = $this->documentNumberService->generate('SJ', 'delivery_orders', 'do_number', $branchId);

            $deliveryOrder = DeliveryOrder::withoutBranchScope()->create([
                'branch_id' => $branchId,
                'do_number' => $doNumber,
                'sales_invoice_id' => $invoice->id,
                'warehouse_id' => $warehouseId,
                'delivery_date' => now(),
                'driver_id' => $payload['driver_id'] ?? null,
                'vehicle_plate' => $payload['vehicle_plate'] ?? null,
                'shipping_address' => $payload['shipping_address'] ?? $invoice->customer?->address,
                'recipient_name' => $payload['recipient_name'] ?? $invoice->customer?->name,
                'status' => $status,
                'notes' => $payload['notes'] ?? null,
                'created_by' => $createdBy,
            ]);

            foreach ($itemsInput as $line) {
                $qty = round((float) $line['qty'], 4);
                if ($qty <= 0) {
                    continue;
                }

                /** @var SalesInvoiceItem $invoiceItem */
                $invoiceItem = SalesInvoiceItem::query()
                    ->with('product')
                    ->where('sales_invoice_id', $invoice->id)
                    ->whereKey((int) $line['sales_invoice_item_id'])
                    ->lockForUpdate()
                    ->firstOrFail();

                $shipBaseQty = round($qty * (float) $invoiceItem->conversion_rate, 4);

                $returnedBaseQty = round((float) $invoiceItem->salesReturnItems()->sum('base_qty'), 4);
                $deliverableRemaining = max(
                    0.0,
                    round((float) $invoiceItem->base_qty - $returnedBaseQty - (float) $invoiceItem->delivered_base_qty, 4)
                );

                if ($shipBaseQty > $deliverableRemaining + 0.0001) {
                    throw new DomainException(
                        sprintf(
                            'Kuantitas kirim [%s] (%s) melebihi sisa hak barang titip pelanggan (%s).',
                            $invoiceItem->product->name,
                            number_format($shipBaseQty, 2, ',', '.'),
                            number_format($deliverableRemaining, 2, ',', '.')
                        )
                    );
                }

                $stockBaseQtyToDeduct = $shipBaseQty;

                // Handle reserved off-cut piece if linked
                if ($invoiceItem->offcut_id !== null) {
                    $offcut = ProductOffcut::query()->whereKey($invoiceItem->offcut_id)->lockForUpdate()->first();
                    if ($offcut && $offcut->status === 'RESERVED') {
                        $offcut->update(['status' => 'SOLD']);
                        $stockBaseQtyToDeduct = max(0.0, round($stockBaseQtyToDeduct - (float) $offcut->length_base, 4));
                    }
                }

                if ($stockBaseQtyToDeduct > 0) {
                    // Lock all branch warehouse stock rows for this product in ID order to safely release reservation
                    $branchStocks = InventoryStock::query()
                        ->where('product_id', $invoiceItem->product_id)
                        ->whereIn('warehouse_id', $branchWarehouseIds)
                        ->orderBy('warehouse_id')
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('warehouse_id');

                    /** @var InventoryStock|null $shipStock */
                    $shipStock = $branchStocks->get($warehouseId);

                    if (! $shipStock || round((float) $shipStock->base_qty, 4) + 0.0001 < $stockBaseQtyToDeduct) {
                        $physAvail = $shipStock ? round((float) $shipStock->base_qty, 4) : 0.0;
                        throw new InsufficientStockException(
                            "Stok fisik [{$invoiceItem->product->name}] di gudang pengiriman tidak mencukupi.",
                            $invoiceItem->product_id,
                            $invoiceItem->product->name,
                            $stockBaseQtyToDeduct,
                            $physAvail
                        );
                    }

                    // 1. Release reserved_base_qty starting from shipping warehouse first, then sibling branch warehouses
                    $remainingReservationToRelease = $stockBaseQtyToDeduct;

                    if ((float) $shipStock->reserved_base_qty > 0) {
                        $releaseHere = min($remainingReservationToRelease, round((float) $shipStock->reserved_base_qty, 4));
                        $shipStock->reserved_base_qty = round((float) $shipStock->reserved_base_qty - $releaseHere, 4);
                        $remainingReservationToRelease = round($remainingReservationToRelease - $releaseHere, 4);
                    }

                    if ($remainingReservationToRelease > 0) {
                        foreach ($branchStocks as $whId => $siblingStock) {
                            if ((int) $whId === $warehouseId || $remainingReservationToRelease <= 0) {
                                continue;
                            }
                            if ((float) $siblingStock->reserved_base_qty > 0) {
                                $releaseSibling = min($remainingReservationToRelease, round((float) $siblingStock->reserved_base_qty, 4));
                                $siblingStock->update([
                                    'reserved_base_qty' => round((float) $siblingStock->reserved_base_qty - $releaseSibling, 4),
                                ]);
                                $remainingReservationToRelease = round($remainingReservationToRelease - $releaseSibling, 4);
                            }
                        }
                    }

                    // If shipping from a warehouse that also holds other customers' reservations, ensure we don't eat into others' reservations
                    $projectedAvailableAtShipWh = round(
                        ((float) $shipStock->base_qty - $stockBaseQtyToDeduct) - (float) $shipStock->reserved_base_qty,
                        4
                    );

                    if ($projectedAvailableAtShipWh < -0.0001) {
                        throw new InsufficientStockException(
                            "Stok di gudang [{$shippingWarehouse->name}] sedang terikat reservasi pelanggan lain.",
                            $invoiceItem->product_id,
                            $invoiceItem->product->name,
                            $stockBaseQtyToDeduct,
                            max(0.0, round((float) $shipStock->base_qty - (float) $shipStock->reserved_base_qty, 4))
                        );
                    }

                    // 2. Deduct physical base_qty on shipping warehouse
                    $newPhysicalBaseQty = round((float) $shipStock->base_qty - $stockBaseQtyToDeduct, 4);
                    $shipStock->base_qty = $newPhysicalBaseQty;
                    $shipStock->save();

                    StockMovement::query()->create([
                        'product_id' => $invoiceItem->product_id,
                        'warehouse_id' => $warehouseId,
                        'movement_type' => MovementType::OUT_DELIVERY,
                        'reference_type' => 'delivery_orders',
                        'reference_id' => $deliveryOrder->id,
                        'base_qty_delta' => -$stockBaseQtyToDeduct,
                        'balance_after' => $newPhysicalBaseQty,
                        'notes' => "Pengiriman Surat Jalan {$doNumber} (Nota {$invoice->invoice_number})",
                        'created_by' => $createdBy,
                    ]);
                }

                DeliveryOrderItem::query()->create([
                    'delivery_order_id' => $deliveryOrder->id,
                    'sales_invoice_item_id' => $invoiceItem->id,
                    'product_id' => $invoiceItem->product_id,
                    'product_uom_id' => $invoiceItem->product_uom_id,
                    'qty' => $qty,
                    'base_qty' => $shipBaseQty,
                ]);

                $invoiceItem->update([
                    'delivered_base_qty' => round((float) $invoiceItem->delivered_base_qty + $shipBaseQty, 4),
                ]);
            }

            $this->refreshInvoiceDeliveryStatus($invoice);

            return $deliveryOrder->load(['items.product', 'items.productUom.unit', 'salesInvoice']);
        });
    }

    /**
     * Confirm final project site delivery receipt by driver/admin.
     */
    public function markDelivered(int $deliveryOrderId, ?string $recipientName = null, ?string $notes = null): DeliveryOrder
    {
        return DB::transaction(function () use ($deliveryOrderId, $recipientName, $notes): DeliveryOrder {
            /** @var DeliveryOrder $do */
            $do = DeliveryOrder::withoutBranchScope()
                ->whereKey($deliveryOrderId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($do->status === 'CANCELLED') {
                throw new DomainException('Surat Jalan yang sudah dibatalkan tidak dapat diubah menjadi DELIVERED.');
            }

            $do->update([
                'status' => 'DELIVERED',
                'recipient_name' => $recipientName ?: $do->recipient_name,
                'notes' => $notes ? trim(($do->notes ? $do->notes."\n" : '').$notes) : $do->notes,
            ]);

            return $do->refresh();
        });
    }

    public function refreshInvoiceDeliveryStatus(SalesInvoice $invoice): void
    {
        $allItems = $invoice->items()->get();
        $allFulfilled = true;
        $anyDelivered = false;

        foreach ($allItems as $item) {
            $returnedBase = round((float) $item->salesReturnItems()->sum('base_qty'), 4);
            $netRequired = max(0.0, round((float) $item->base_qty - $returnedBase, 4));
            $delivered = round((float) $item->delivered_base_qty, 4);

            if ($delivered > 0) {
                $anyDelivered = true;
            }

            if ($delivered + 0.0001 < $netRequired) {
                $allFulfilled = false;
            }
        }

        $newStatus = $allFulfilled ? 'COMPLETED' : ($anyDelivered ? 'PARTIAL' : 'PENDING');
        $invoice->update(['delivery_status' => $newStatus]);
    }
}
