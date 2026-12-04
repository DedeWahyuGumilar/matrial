<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesInvoiceItem extends Model
{
    public $timestamps = false;

    protected $table = 'sales_invoice_items';

    protected $fillable = [
        'sales_invoice_id',
        'product_id',
        'product_uom_id',
        'offcut_id',
        'qty',
        'conversion_rate',
        'base_qty',
        'delivered_base_qty',
        'store_unit_price',
        'contractor_markup_unit',
        'printed_unit_price',
        'discount_amount',
        'store_subtotal',
        'contractor_markup_subtotal',
        'subtotal',
        'cost_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'qty' => 'decimal:4',
            'conversion_rate' => 'decimal:4',
            'base_qty' => 'decimal:4',
            'delivered_base_qty' => 'decimal:4',
            'store_unit_price' => 'decimal:2',
            'contractor_markup_unit' => 'decimal:2',
            'printed_unit_price' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'store_subtotal' => 'decimal:2',
            'contractor_markup_subtotal' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'cost_snapshot' => 'decimal:2',
        ];
    }

    public function remainingUndeliveredBaseQty(): float
    {
        return max(0.0, (float) $this->base_qty - (float) $this->delivered_base_qty);
    }

    public function salesInvoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class, 'sales_invoice_id')->withoutGlobalScopes();
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function productUom(): BelongsTo
    {
        return $this->belongsTo(ProductUom::class, 'product_uom_id');
    }

    public function offcut(): BelongsTo
    {
        return $this->belongsTo(ProductOffcut::class, 'offcut_id');
    }

    public function deliveryOrderItems(): HasMany
    {
        return $this->hasMany(DeliveryOrderItem::class, 'sales_invoice_item_id');
    }

    public function salesReturnItems(): HasMany
    {
        return $this->hasMany(SalesReturnItem::class, 'sales_invoice_item_id');
    }
}
