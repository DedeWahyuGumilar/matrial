<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryStock extends Model
{
    public const CREATED_AT = null;

    protected $table = 'inventory_stocks';

    /**
     * Note: available_base_qty is a MySQL STORED GENERATED column (base_qty - reserved_base_qty),
     * so it must not be mass-assigned directly.
     */
    protected $fillable = [
        'product_id',
        'warehouse_id',
        'base_qty',
        'reserved_base_qty',
        'min_warehouse_qty_base',
    ];

    protected function casts(): array
    {
        return [
            'base_qty' => 'decimal:4',
            'reserved_base_qty' => 'decimal:4',
            'available_base_qty' => 'decimal:4',
            'min_warehouse_qty_base' => 'decimal:4',
            'updated_at' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id')->withoutGlobalScopes();
    }
}
