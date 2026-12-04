<?php

namespace App\Models;

use App\Enums\CustomerTier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductUom extends Model
{
    public $timestamps = false;

    protected $table = 'product_uoms';

    protected $fillable = [
        'product_id',
        'unit_id',
        'conversion_rate',
        'is_base_unit',
        'is_default_sell',
        'is_default_purchase',
    ];

    protected function casts(): array
    {
        return [
            'conversion_rate' => 'decimal:4',
            'is_base_unit' => 'boolean',
            'is_default_sell' => 'boolean',
            'is_default_purchase' => 'boolean',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'unit_id');
    }

    public function prices(): HasMany
    {
        return $this->hasMany(ProductPrice::class, 'product_uom_id');
    }

    public function resolvePrice(CustomerTier|string $tier, ?int $branchId = null): ?ProductPrice
    {
        return ProductPrice::resolveForUom($this->id, $tier, $branchId);
    }
}
