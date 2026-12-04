<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductOffcut extends Model
{
    protected $table = 'product_offcuts';

    protected $fillable = [
        'product_id',
        'warehouse_id',
        'length_base',
        'status',
        'source_reference',
    ];

    protected function casts(): array
    {
        return [
            'length_base' => 'decimal:4',
            'created_at' => 'datetime',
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
