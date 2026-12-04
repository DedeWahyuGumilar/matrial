<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContractorMarkupPayout extends Model
{
    use BelongsToBranch;

    public const UPDATED_AT = null;

    protected $table = 'contractor_markup_payouts';

    protected $fillable = [
        'branch_id',
        'payout_number',
        'contractor_id',
        'financial_account_id',
        'cashier_shift_id',
        'payout_date',
        'amount',
        'payment_method',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'payout_date' => 'datetime',
            'amount' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'contractor_id');
    }

    public function financialAccount(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class, 'financial_account_id')->withoutGlobalScopes();
    }

    public function cashierShift(): BelongsTo
    {
        return $this->belongsTo(CashierShift::class, 'cashier_shift_id')->withoutGlobalScopes();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
