<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesInvoice extends Model
{
    use BelongsToBranch;

    public const UPDATED_AT = null;

    protected $table = 'sales_invoices';

    protected $fillable = [
        'branch_id',
        'cashier_shift_id',
        'invoice_number',
        'daily_queue_no',
        'customer_id',
        'contractor_id',
        'invoice_date',
        'due_date',
        'store_subtotal',
        'contractor_markup_total',
        'discount_amount',
        'shipping_fee',
        'grand_total',
        'paid_amount',
        'previous_ar_balance',
        'status',
        'payment_status',
        'delivery_status',
        'print_count',
        'last_printed_at',
        'notes',
        'created_by',
        'approved_by',
    ];

    protected function casts(): array
    {
        return [
            'daily_queue_no' => 'integer',
            'invoice_date' => 'datetime',
            'due_date' => 'date',
            'store_subtotal' => 'decimal:2',
            'contractor_markup_total' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'shipping_fee' => 'decimal:2',
            'grand_total' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'previous_ar_balance' => 'decimal:2',
            'print_count' => 'integer',
            'last_printed_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function remainingArBalance(): float
    {
        return max(0.0, (float) $this->grand_total - (float) $this->paid_amount);
    }

    public function cashierShift(): BelongsTo
    {
        return $this->belongsTo(CashierShift::class, 'cashier_shift_id')->withoutGlobalScopes();
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'contractor_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SalesInvoiceItem::class, 'sales_invoice_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SalesPayment::class, 'sales_invoice_id');
    }

    public function deliveryOrders(): HasMany
    {
        return $this->hasMany(DeliveryOrder::class, 'sales_invoice_id');
    }

    public function arAllocations(): HasMany
    {
        return $this->hasMany(ArPaymentAllocation::class, 'sales_invoice_id');
    }

    public function returns(): HasMany
    {
        return $this->hasMany(SalesReturn::class, 'sales_invoice_id');
    }
}
