<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Models\Branch;
use App\Models\CashierShift;
use App\Models\Category;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\ProductOffcut;
use App\Models\ProductPrice;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Models\Warehouse;

/**
 * Read-only query builder for the POS screen props.
 * Strict RBAC: weighted_avg_cost (HPP), min-margin prices and cost_snapshot are only exposed to OWNER.
 */
class PosCatalogService
{
    private const TIERS = ['RETAIL', 'TUKANG', 'KONTRAKTOR'];

    public function buildPosProps(int $branchId, User $user): array
    {
        $isOwner = $user->isOwner();

        $branch = Branch::query()->findOrFail($branchId, ['id', 'code', 'name', 'thermal_paper_width', 'receipt_header_name']);

        $warehouses = Warehouse::forBranch($branchId)
            ->where('is_active', true)
            ->orderByRaw("CASE WHEN type = 'STOREFRONT' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->get(['id', 'branch_id', 'code', 'name', 'type']);

        $warehouseIds = $warehouses->pluck('id')->all();

        $financialAccounts = FinancialAccount::forBranch($branchId)
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'name', 'account_type', 'current_balance'])
            ->map(fn (FinancialAccount $a) => [
                'id' => $a->id,
                'name' => $a->name,
                'account_type' => $a->account_type->value,
                // Kasir only needs drawer balances; bank/safe balances are Owner-only.
                'current_balance' => ($isOwner || $a->account_type === AccountType::CASH_DRAWER)
                    ? (float) $a->current_balance
                    : null,
            ])
            ->values();

        $openShift = CashierShift::forBranch($branchId)
            ->where('user_id', $user->id)
            ->where('status', 'OPEN')
            ->with('financialAccount:id,name,account_type')
            ->first();

        return [
            'branch' => $branch,
            'warehouses' => $warehouses,
            'financialAccounts' => $financialAccounts,
            'openShift' => $openShift,
            'categories' => Category::query()
                ->whereHas('products', fn ($q) => $q->where('is_active', true))
                ->orderBy('name')
                ->get(['id', 'name']),
            'customers' => Customer::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'code', 'name', 'tier', 'credit_limit', 'current_ar_balance', 'deposit_balance', 'markup_payable_balance']),
            'products' => $this->buildProducts($branchId, $warehouseIds, $isOwner),
            'holdCarts' => $this->buildHoldCarts($branchId),
            'recentInvoices' => SalesInvoice::forBranch($branchId)
                ->where('status', '!=', 'HOLD')
                ->with('customer:id,name')
                ->orderByDesc('id')
                ->limit(30)
                ->get(['id', 'invoice_number', 'daily_queue_no', 'customer_id', 'grand_total', 'status', 'payment_status', 'delivery_status', 'print_count', 'invoice_date']),
        ];
    }

    /**
     * @param  array<int, int>  $warehouseIds
     * @return array<int, array<string, mixed>>
     */
    protected function buildProducts(int $branchId, array $warehouseIds, bool $isOwner): array
    {
        $products = Product::query()
            ->where('is_active', true)
            ->with(['baseUnit:id,code', 'uoms.unit:id,code'])
            ->orderBy('name')
            ->get();

        $uomIds = $products->flatMap(fn (Product $p) => $p->uoms->pluck('id'))->all();

        // Branch-specific price override wins over global (branch_id IS NULL) price.
        $priceMap = [];
        $prices = ProductPrice::query()
            ->whereIn('product_uom_id', $uomIds)
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branchId))
            ->get();

        foreach ($prices as $price) {
            $tier = $price->customer_tier->value;
            $existing = $priceMap[$price->product_uom_id][$tier] ?? null;
            if ($existing === null || ($existing->branch_id === null && $price->branch_id !== null)) {
                $priceMap[$price->product_uom_id][$tier] = $price;
            }
        }

        $stocksByProduct = InventoryStock::query()
            ->whereIn('warehouse_id', $warehouseIds)
            ->get()
            ->groupBy('product_id');

        $offcutsByProduct = ProductOffcut::query()
            ->whereIn('warehouse_id', $warehouseIds)
            ->where('status', 'AVAILABLE')
            ->orderBy('length_base')
            ->get(['id', 'product_id', 'warehouse_id', 'length_base', 'source_reference'])
            ->groupBy('product_id');

        return $products->map(function (Product $product) use ($priceMap, $stocksByProduct, $offcutsByProduct, $isOwner) {
            $wac = (float) $product->weighted_avg_cost;

            $uoms = $product->uoms
                ->sortBy(fn ($u) => (float) $u->conversion_rate)
                ->values()
                ->map(function ($uom) use ($priceMap, $wac, $isOwner) {
                    $rate = (float) $uom->conversion_rate;
                    $tierPrices = [];
                    $minAllowed = [];

                    foreach (self::TIERS as $tier) {
                        $priceRow = $priceMap[$uom->id][$tier] ?? null;
                        $tierPrices[$tier] = $priceRow ? (float) $priceRow->sell_price : 0.0;
                        $marginPct = $priceRow ? (float) $priceRow->min_margin_pct : 5.0;
                        $minAllowed[$tier] = round($wac * $rate * (1 + $marginPct / 100), 2);
                    }

                    $row = [
                        'id' => $uom->id,
                        'unit_code' => $uom->unit?->code,
                        'conversion_rate' => $rate,
                        'is_base_unit' => (bool) $uom->is_base_unit,
                        'is_default_sell' => (bool) $uom->is_default_sell,
                        'prices' => $tierPrices,
                    ];

                    // Minimum allowed price is derived from HPP, so it is never sent to KASIR.
                    if ($isOwner) {
                        $row['min_allowed_prices'] = $minAllowed;
                    }

                    return $row;
                })
                ->all();

            $stocks = [];
            foreach ($stocksByProduct->get($product->id, collect()) as $stock) {
                $stocks[$stock->warehouse_id] = [
                    'base_qty' => (float) $stock->base_qty,
                    'reserved_base_qty' => (float) $stock->reserved_base_qty,
                    'available_base_qty' => (float) $stock->available_base_qty,
                ];
            }

            $offcuts = [];
            foreach ($offcutsByProduct->get($product->id, collect()) as $offcut) {
                $offcuts[$offcut->warehouse_id][] = [
                    'id' => $offcut->id,
                    'length_base' => (float) $offcut->length_base,
                    'source_reference' => $offcut->source_reference,
                ];
            }

            $row = [
                'id' => $product->id,
                'short_code' => $product->short_code,
                'sku' => $product->sku,
                'name' => $product->name,
                'category_id' => $product->category_id,
                'is_cuttable' => (bool) $product->is_cuttable,
                'standard_length_base' => $product->standard_length_base !== null ? (float) $product->standard_length_base : null,
                'base_unit_code' => $product->baseUnit?->code,
                'uoms' => $uoms,
                'stocks_by_warehouse' => (object) $stocks,
                'offcuts_by_warehouse' => (object) $offcuts,
            ];

            if ($isOwner) {
                $row['weighted_avg_cost'] = $wac;
            }

            return $row;
        })->all();
    }

    /**
     * HOLD carts with an explicit field whitelist (cost_snapshot must never reach the POS client).
     */
    protected function buildHoldCarts(int $branchId): array
    {
        return SalesInvoice::forBranch($branchId)
            ->where('status', 'HOLD')
            ->with(['customer:id,name', 'items'])
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(fn (SalesInvoice $inv) => [
                'id' => $inv->id,
                'invoice_number' => $inv->invoice_number,
                'customer_id' => $inv->customer_id,
                'contractor_id' => $inv->contractor_id,
                'customer' => $inv->customer ? ['id' => $inv->customer->id, 'name' => $inv->customer->name] : null,
                'delivery_status' => $inv->delivery_status,
                'discount_amount' => (float) $inv->discount_amount,
                'shipping_fee' => (float) $inv->shipping_fee,
                'grand_total' => (float) $inv->grand_total,
                'notes' => $inv->notes,
                'items' => $inv->items->map(fn ($item) => [
                    'id' => $item->id,
                    'product_id' => $item->product_id,
                    'product_uom_id' => $item->product_uom_id,
                    'offcut_id' => $item->offcut_id,
                    'qty' => (float) $item->qty,
                    'store_unit_price' => (float) $item->store_unit_price,
                    'contractor_markup_unit' => (float) $item->contractor_markup_unit,
                    'discount_amount' => (float) $item->discount_amount,
                ])->values()->all(),
            ])
            ->all();
    }
}
