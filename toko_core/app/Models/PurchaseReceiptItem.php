<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseReceiptItem extends Model
{
    public $timestamps = false;

    protected $table = 'purchase_receipt_items';

    protected $fillable = [
        'purchase_receipt_id',
        'product_id',
        'product_uom_id',
        'paid_qty',
        'bonus_qty',
        'rejected_qty',
        'conversion_rate',
        'total_base_qty_in',
        'unit_cost',
        'subtotal',
    ];

    protected function casts(): array
    {
        return [
            'paid_qty' => 'decimal:4',
            'bonus_qty' => 'decimal:4',
            'rejected_qty' => 'decimal:4',
            'conversion_rate' => 'decimal:4',
            'total_base_qty_in' => 'decimal:4',
            'unit_cost' => 'decimal:2',
            'subtotal' => 'decimal:2',
        ];
    }

    public function purchaseReceipt(): BelongsTo
    {
        return $this->belongsTo(PurchaseReceipt::class, 'purchase_receipt_id')->withoutGlobalScopes();
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function productUom(): BelongsTo
    {
        return $this->belongsTo(ProductUom::class, 'product_uom_id');
    }
}
