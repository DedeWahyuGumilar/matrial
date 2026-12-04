<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ArPaymentAllocation extends Model
{
    public $timestamps = false;

    protected $table = 'ar_payment_allocations';

    protected $fillable = [
        'ar_payment_id',
        'sales_invoice_id',
        'allocated_amount',
    ];

    protected function casts(): array
    {
        return [
            'allocated_amount' => 'decimal:2',
        ];
    }

    public function arPayment(): BelongsTo
    {
        return $this->belongsTo(ArPayment::class, 'ar_payment_id')->withoutGlobalScopes();
    }

    public function salesInvoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class, 'sales_invoice_id')->withoutGlobalScopes();
    }
}
