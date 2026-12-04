<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeliveryOrderItem extends Model
{
    public $timestamps = false;

    protected $table = 'delivery_order_items';

    protected $fillable = [
        'delivery_order_id',
        'sales_invoice_item_id',
        'product_id',
        'product_uom_id',
        'qty',
        'base_qty',
    ];

    protected function casts(): array
    {
        return [
            'qty' => 'decimal:4',
            'base_qty' => 'decimal:4',
        ];
    }

    public function deliveryOrder(): BelongsTo
    {
        return $this->belongsTo(DeliveryOrder::class, 'delivery_order_id')->withoutGlobalScopes();
    }

    public function salesInvoiceItem(): BelongsTo
    {
        return $this->belongsTo(SalesInvoiceItem::class, 'sales_invoice_item_id');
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
