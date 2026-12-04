<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalesReturnItem extends Model
{
    public $timestamps = false;

    protected $table = 'sales_return_items';

    protected $fillable = [
        'sales_return_id',
        'sales_invoice_item_id',
        'product_id',
        'base_qty',
        'store_refund_unit_base',
        'markup_deduct_unit_base',
        'subtotal',
        'condition',
    ];

    protected function casts(): array
    {
        return [
            'base_qty' => 'decimal:4',
            'store_refund_unit_base' => 'decimal:2',
            'markup_deduct_unit_base' => 'decimal:2',
            'subtotal' => 'decimal:2',
        ];
    }

    public function salesReturn(): BelongsTo
    {
        return $this->belongsTo(SalesReturn::class, 'sales_return_id')->withoutGlobalScopes();
    }

    public function salesInvoiceItem(): BelongsTo
    {
        return $this->belongsTo(SalesInvoiceItem::class, 'sales_invoice_item_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }
}
