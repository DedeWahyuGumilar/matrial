<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesReturn extends Model
{
    use BelongsToBranch;

    public const UPDATED_AT = null;

    protected $table = 'sales_returns';

    protected $fillable = [
        'branch_id',
        'return_number',
        'sales_invoice_id',
        'customer_id',
        'warehouse_id',
        'financial_account_id',
        'return_date',
        'store_refund_amount',
        'contractor_markup_deduction',
        'total_refund_amount',
        'settlement_type',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'return_date' => 'datetime',
            'store_refund_amount' => 'decimal:2',
            'contractor_markup_deduction' => 'decimal:2',
            'total_refund_amount' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    public function salesInvoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class, 'sales_invoice_id')->withoutGlobalScopes();
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id')->withoutGlobalScopes();
    }

    public function financialAccount(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class, 'financial_account_id')->withoutGlobalScopes();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SalesReturnItem::class, 'sales_return_id');
    }
}
