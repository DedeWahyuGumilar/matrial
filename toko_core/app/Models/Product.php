<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    protected $table = 'products';

    protected $fillable = [
        'category_id',
        'sku',
        'short_code',
        'name',
        'image_url',
        'base_unit_id',
        'is_cuttable',
        'standard_length_base',
        'min_usable_offcut_base',
        'min_stock_alert_base',
        'weighted_avg_cost',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_cuttable' => 'boolean',
            'standard_length_base' => 'decimal:4',
            'min_usable_offcut_base' => 'decimal:4',
            'min_stock_alert_base' => 'decimal:4',
            'weighted_avg_cost' => 'decimal:2',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    public function baseUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'base_unit_id');
    }

    public function uoms(): HasMany
    {
        return $this->hasMany(ProductUom::class, 'product_id');
    }

    public function inventoryStocks(): HasMany
    {
        return $this->hasMany(InventoryStock::class, 'product_id');
    }

    public function offcuts(): HasMany
    {
        return $this->hasMany(ProductOffcut::class, 'product_id');
    }

    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class, 'product_id');
    }
}
