<?php

namespace App\Services;

use App\Enums\MovementType;
use App\Exceptions\InsufficientStockException;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\ProductUom;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use DomainException;
use Illuminate\Support\Facades\DB;

class StockTransferService
{
    public function __construct(
        protected DocumentNumberService $documentNumberService,
    ) {}

    /**
     * Execute an atomic stock transfer between two warehouses (intra-branch or inter-branch).
     *
     * @param  array<int, array{product_id: int, product_uom_id: int, qty: float|int|string}>  $items
     */
    public function transfer(
        int $fromWarehouseId,
        int $toWarehouseId,
        array $items,
        int $createdBy,
        ?string $notes = null,
    ): StockTransfer {
        return DB::transaction(function () use ($fromWarehouseId, $toWarehouseId, $items, $createdBy, $notes): StockTransfer {
            if ($fromWarehouseId === $toWarehouseId) {
                throw new DomainException('Gudang asal dan gudang tujuan transfer tidak boleh sama.');
            }

            if (empty($items)) {
                throw new DomainException('Daftar barang mutasi gudang tidak boleh kosong.');
            }

            $transferNumber = $this->documentNumberService->generate('TRF', 'stock_transfers', 'transfer_number');

            $transfer = StockTransfer::query()->create([
                'transfer_number' => $transferNumber,
                'from_warehouse_id' => $fromWarehouseId,
                'to_warehouse_id' => $toWarehouseId,
                'status' => 'COMPLETED',
                'notes' => $notes,
                'created_by' => $createdBy,
                'completed_at' => now(),
            ]);

            foreach ($items as $line) {
                $qty = round((float) $line['qty'], 4);
                if ($qty <= 0) {
                    throw new DomainException('Kuantitas transfer harus lebih besar dari 0.');
                }

                /** @var Product $product */
                $product = Product::query()->findOrFail((int) $line['product_id']);
                /** @var ProductUom $uom */
                $uom = ProductUom::query()
                    ->where('product_id', $product->id)
                    ->whereKey((int) $line['product_uom_id'])
                    ->firstOrFail();

                $baseQty = round($qty * (float) $uom->conversion_rate, 4);

                // Ensure destination stock row exists before ordered locking to avoid gap deadlocks
                InventoryStock::query()->firstOrCreate(
                    ['product_id' => $product->id, 'warehouse_id' => $toWarehouseId],
                    ['base_qty' => 0.0000, 'reserved_base_qty' => 0.0000, 'min_warehouse_qty_base' => 0.0000]
                );

                $lockedStocks = InventoryStock::query()
                    ->where('product_id', $product->id)
                    ->whereIn('warehouse_id', [$fromWarehouseId, $toWarehouseId])
                    ->orderBy('warehouse_id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('warehouse_id');

                /** @var InventoryStock|null $sourceStock */
                $sourceStock = $lockedStocks->get($fromWarehouseId);
                $availableBase = $sourceStock ? round((float) $sourceStock->available_base_qty, 4) : 0.0;

                if (! $sourceStock || $availableBase + 0.0001 < $baseQty) {
                    throw new InsufficientStockException(
                        "Stok bebas [{$product->name}] di gudang asal tidak mencukupi untuk ditransfer.",
                        $product->id,
                        $product->name,
                        $baseQty,
                        $availableBase
                    );
                }

                /** @var InventoryStock $destStock */
                $destStock = $lockedStocks->get($toWarehouseId);

                $newSourceBase = round((float) $sourceStock->base_qty - $baseQty, 4);
                $newDestBase = round((float) $destStock->base_qty + $baseQty, 4);

                $sourceStock->update(['base_qty' => $newSourceBase]);
                $destStock->update(['base_qty' => $newDestBase]);

                StockTransferItem::query()->create([
                    'stock_transfer_id' => $transfer->id,
                    'product_id' => $product->id,
                    'product_uom_id' => $uom->id,
                    'qty' => $qty,
                    'base_qty' => $baseQty,
                ]);

                StockMovement::query()->create([
                    'product_id' => $product->id,
                    'warehouse_id' => $fromWarehouseId,
                    'movement_type' => MovementType::TRANSFER_OUT,
                    'reference_type' => 'stock_transfers',
                    'reference_id' => $transfer->id,
                    'base_qty_delta' => -$baseQty,
                    'balance_after' => $newSourceBase,
                    'notes' => "Mutasi keluar {$transferNumber}",
                    'created_by' => $createdBy,
                ]);

                StockMovement::query()->create([
                    'product_id' => $product->id,
                    'warehouse_id' => $toWarehouseId,
                    'movement_type' => MovementType::TRANSFER_IN,
                    'reference_type' => 'stock_transfers',
                    'reference_id' => $transfer->id,
                    'base_qty_delta' => $baseQty,
                    'balance_after' => $newDestBase,
                    'notes' => "Mutasi masuk {$transferNumber}",
                    'created_by' => $createdBy,
                ]);
            }

            return $transfer->load('items');
        });
    }
}
