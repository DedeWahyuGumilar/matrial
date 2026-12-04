<?php

namespace App\Models;

use App\Enums\CustomerTier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductPrice extends Model
{
    public const CREATED_AT = null;

    protected $table = 'product_prices';

    protected $fillable = [
        'product_uom_id',
        'branch_id',
        'customer_tier',
        'sell_price',
        'min_margin_pct',
    ];

    protected function casts(): array
    {
        return [
            'customer_tier' => CustomerTier::class,
            'sell_price' => 'decimal:2',
            'min_margin_pct' => 'decimal:2',
            'updated_at' => 'datetime',
        ];
    }

    public function productUom(): BelongsTo
    {
        return $this->belongsTo(ProductUom::class, 'product_uom_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    /**
     * Resolve branch-specific price override first, falling back to global (branch_id IS NULL).
     */
    public static function resolveForUom(int $productUomId, CustomerTier|string $tier, ?int $branchId = null): ?self
    {
        $tierValue = $tier instanceof CustomerTier ? $tier->value : $tier;

        return static::query()
            ->where('product_uom_id', $productUomId)
            ->where('customer_tier', $tierValue)
            ->where(function ($query) use ($branchId) {
                $query->whereNull('branch_id');
                if ($branchId !== null) {
                    $query->orWhere('branch_id', $branchId);
                }
            })
            ->orderByRaw('CASE WHEN branch_id IS NULL THEN 1 ELSE 0 END ASC')
            ->first();
    }
}
