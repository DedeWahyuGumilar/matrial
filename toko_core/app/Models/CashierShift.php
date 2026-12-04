<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CashierShift extends Model
{
    use BelongsToBranch;

    public $timestamps = false;

    protected $table = 'cashier_shifts';

    protected $fillable = [
        'branch_id',
        'user_id',
        'financial_account_id',
        'opened_at',
        'closed_at',
        'opening_cash',
        'expected_closing_cash',
        'actual_closing_cash',
        'difference_amount',
        'status',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            'opening_cash' => 'decimal:2',
            'expected_closing_cash' => 'decimal:2',
            'actual_closing_cash' => 'decimal:2',
            'difference_amount' => 'decimal:2',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function financialAccount(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class, 'financial_account_id')->withoutGlobalScopes();
    }

    public function salesInvoices(): HasMany
    {
        return $this->hasMany(SalesInvoice::class, 'cashier_shift_id');
    }

    public function salesPayments(): HasMany
    {
        return $this->hasMany(SalesPayment::class, 'cashier_shift_id');
    }

    public function cashTransactions(): HasMany
    {
        return $this->hasMany(CashTransaction::class, 'cashier_shift_id');
    }
}
