<?php

namespace App\Services;

use App\Enums\MovementType;
use App\Exceptions\InsufficientStockException;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\ProductOffcut;
use App\Models\StockMovement;
use DomainException;
use Illuminate\Support\Facades\DB;

class OffcutAllocationService
{
    /**
     * Allocate stock/off-cuts for a cuttable item (PVC pipe, cable, zinc sheet).
     *
     * Rules (Section 3 of start.txt):
     * 1. Query `product_offcuts` (`status = 'AVAILABLE'`, `ORDER BY length_base ASC`) first.
     * 2. If an offcut fits, use it (and if remaining scrap >= min_usable_offcut_base, store the remainder back as AVAILABLE).
     * 3. If no offcut fits, deduct 1 full standard length (`standard_length_base`) from `inventory_stocks`,
     *    log `OFFCUT_CONVERSION` in `stock_movements`, and insert remaining length into `product_offcuts`
     *    if `>= min_usable_offcut_base`.
     *
     * @return array{
     *   full_stock_base_qty: float,
     *   offcut_id: int|null,
     *   remainder_offcut_id: int|null,
     *   cut_from_new_standard_length: bool
     * }
     */
    public function allocate(
        Product $product,
        int $warehouseId,
        float $requestedBaseQty,
        bool $isImmediateDelivery,
        string $sourceReference,
        int $referenceId,
        int $userId,
        ?int $explicitOffcutId = null,
    ): array {
        return DB::transaction(function () use (
            $product,
            $warehouseId,
            $requestedBaseQty,
            $isImmediateDelivery,
            $sourceReference,
            $referenceId,
            $userId,
            $explicitOffcutId
        ): array {
            if (! $product->is_cuttable) {
                return [
                    'full_stock_base_qty' => round($requestedBaseQty, 4),
                    'offcut_id' => null,
                    'remainder_offcut_id' => null,
                    'cut_from_new_standard_length' => false,
                ];
            }

            $standardLength = round((float) $product->standard_length_base, 4);
            $minUsableOffcut = round((float) ($product->min_usable_offcut_base ?? 0), 4);
            $totalRequested = round($requestedBaseQty, 4);

            if ($standardLength <= 0) {
                throw new DomainException("Produk potongan [{$product->name}] belum memiliki konfigurasi standard_length_base.");
            }

            if ($totalRequested <= 0) {
                throw new DomainException('Panjang barang potongan harus lebih besar dari 0.');
            }

            $targetPieceStatus = $isImmediateDelivery ? 'SOLD' : 'RESERVED';

            // Case 1: Cashier explicitly selected a specific available off-cut piece
            if ($explicitOffcutId !== null) {
                /** @var ProductOffcut $selectedOffcut */
                $selectedOffcut = ProductOffcut::query()
                    ->whereKey($explicitOffcutId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ((int) $selectedOffcut->product_id !== (int) $product->id || (int) $selectedOffcut->warehouse_id !== $warehouseId) {
                    throw new DomainException('Potongan off-cut tidak sesuai dengan produk atau gudang transaksi.');
                }

                if ($selectedOffcut->status !== 'AVAILABLE') {
                    throw new DomainException("Potongan off-cut #{$selectedOffcut->id} sudah tidak berstatus AVAILABLE.");
                }

                $offcutLen = round((float) $selectedOffcut->length_base, 4);
                if ($offcutLen + 0.0001 < $totalRequested) {
                    throw new DomainException("Panjang potongan off-cut ({$offcutLen}) kurang dari kebutuhan ({$totalRequested}).");
                }

                $remainder = round($offcutLen - $totalRequested, 4);
                $selectedOffcut->update([
                    'length_base' => $totalRequested,
                    'status' => $targetPieceStatus,
                ]);

                $remainderOffcut = null;
                if ($remainder >= $minUsableOffcut && $remainder > 0) {
                    $remainderOffcut = ProductOffcut::query()->create([
                        'product_id' => $product->id,
                        'warehouse_id' => $warehouseId,
                        'length_base' => $remainder,
                        'status' => 'AVAILABLE',
                        'source_reference' => $sourceReference,
                    ]);
                }

                return [
                    'full_stock_base_qty' => 0.0,
                    'offcut_id' => $selectedOffcut->id,
                    'remainder_offcut_id' => $remainderOffcut?->id,
                    'cut_from_new_standard_length' => false,
                ];
            }

            // Separate whole standard lengths vs cut length (< standard_length_base)
            $fullUnitsCount = (int) floor(round($totalRequested / $standardLength, 6));
            $fullStockBaseQty = round($fullUnitsCount * $standardLength, 4);
            $cutLengthBase = round($totalRequested - $fullStockBaseQty, 4);

            // Exact whole standard length(s) (e.g. 1 BTG = 400cm, 2 ROLL = 10000cm): fulfill straight from inventory_stocks
            if ($cutLengthBase <= 0.0001) {
                return [
                    'full_stock_base_qty' => $totalRequested,
                    'offcut_id' => null,
                    'remainder_offcut_id' => null,
                    'cut_from_new_standard_length' => false,
                ];
            }

            // Case 2: Best-fit search in product_offcuts (AVAILABLE, ORDER BY length_base ASC)
            /** @var ProductOffcut|null $bestFitOffcut */
            $bestFitOffcut = ProductOffcut::query()
                ->where('product_id', $product->id)
                ->where('warehouse_id', $warehouseId)
                ->where('status', 'AVAILABLE')
                ->where('length_base', '>=', $cutLengthBase)
                ->orderBy('length_base', 'asc')
                ->orderBy('id', 'asc')
                ->lockForUpdate()
                ->first();

            if ($bestFitOffcut !== null) {
                $existingLength = round((float) $bestFitOffcut->length_base, 4);
                $remainder = round($existingLength - $cutLengthBase, 4);

                $bestFitOffcut->update([
                    'length_base' => $cutLengthBase,
                    'status' => $targetPieceStatus,
                ]);

                $remainderOffcut = null;
                if ($remainder >= $minUsableOffcut && $remainder > 0) {
                    $remainderOffcut = ProductOffcut::query()->create([
                        'product_id' => $product->id,
                        'warehouse_id' => $warehouseId,
                        'length_base' => $remainder,
                        'status' => 'AVAILABLE',
                        'source_reference' => $sourceReference,
                    ]);
                }

                return [
                    'full_stock_base_qty' => $fullStockBaseQty,
                    'offcut_id' => $bestFitOffcut->id,
                    'remainder_offcut_id' => $remainderOffcut?->id,
                    'cut_from_new_standard_length' => false,
                ];
            }

            // Case 3: No piece fits -> Cut 1 full standard length from inventory_stocks
            /** @var InventoryStock|null $stock */
            $stock = InventoryStock::query()
                ->where('product_id', $product->id)
                ->where('warehouse_id', $warehouseId)
                ->lockForUpdate()
                ->first();

            $availableBase = $stock ? round((float) $stock->available_base_qty, 4) : 0.0;
            $requiredFromStock = round($fullStockBaseQty + $standardLength, 4);

            if (! $stock || $availableBase + 0.0001 < $requiredFromStock) {
                throw new InsufficientStockException(
                    sprintf(
                        'Stok utuh [%s] tidak cukup untuk dipotong (Tersedia: %s, Dibutuhkan: %s).',
                        $product->name,
                        number_format($availableBase, 2, ',', '.'),
                        number_format($requiredFromStock, 2, ',', '.')
                    ),
                    $product->id,
                    $product->name,
                    $requiredFromStock,
                    $availableBase
                );
            }

            $newBaseQty = round((float) $stock->base_qty - $standardLength, 4);
            $stock->update([
                'base_qty' => $newBaseQty,
            ]);

            StockMovement::query()->create([
                'product_id' => $product->id,
                'warehouse_id' => $warehouseId,
                'movement_type' => MovementType::OFFCUT_CONVERSION,
                'reference_type' => 'sales_invoices',
                'reference_id' => $referenceId,
                'base_qty_delta' => -$standardLength,
                'balance_after' => $newBaseQty,
                'notes' => "Potong 1 satuan standar ({$standardLength}) untuk pesanan potongan {$cutLengthBase} ({$sourceReference})",
                'created_by' => $userId,
            ]);

            $soldPiece = ProductOffcut::query()->create([
                'product_id' => $product->id,
                'warehouse_id' => $warehouseId,
                'length_base' => $cutLengthBase,
                'status' => $targetPieceStatus,
                'source_reference' => $sourceReference,
            ]);

            $remainderLength = round($standardLength - $cutLengthBase, 4);
            $remainderOffcut = null;

            if ($remainderLength >= $minUsableOffcut && $remainderLength > 0) {
                $remainderOffcut = ProductOffcut::query()->create([
                    'product_id' => $product->id,
                    'warehouse_id' => $warehouseId,
                    'length_base' => $remainderLength,
                    'status' => 'AVAILABLE',
                    'source_reference' => $sourceReference,
                ]);
            }

            return [
                'full_stock_base_qty' => $fullStockBaseQty,
                'offcut_id' => $soldPiece->id,
                'remainder_offcut_id' => $remainderOffcut?->id,
                'cut_from_new_standard_length' => true,
            ];
        });
    }
}
