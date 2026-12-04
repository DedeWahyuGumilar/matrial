<?php

namespace App\Models;

use App\Enums\AccountType;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FinancialAccount extends Model
{
    use BelongsToBranch;

    protected $table = 'financial_accounts';

    protected $fillable = [
        'branch_id',
        'name',
        'account_type',
        'account_number',
        'current_balance',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'account_type' => AccountType::class,
            'current_balance' => 'decimal:2',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function cashierShifts(): HasMany
    {
        return $this->hasMany(CashierShift::class, 'financial_account_id');
    }

    public function cashTransactions(): HasMany
    {
        return $this->hasMany(CashTransaction::class, 'financial_account_id');
    }
}
