<?php

namespace App\Models;

use App\Enums\CustomerTier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'customers';

    protected $fillable = [
        'code',
        'name',
        'phone',
        'address',
        'tier',
        'credit_limit',
        'current_ar_balance',
        'deposit_balance',
        'markup_payable_balance',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'tier' => CustomerTier::class,
            'credit_limit' => 'decimal:2',
            'current_ar_balance' => 'decimal:2',
            'deposit_balance' => 'decimal:2',
            'markup_payable_balance' => 'decimal:2',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    public function availableCredit(): float
    {
        return max(0.0, (float) $this->credit_limit - (float) $this->current_ar_balance);
    }

    public function salesInvoices(): HasMany
    {
        return $this->hasMany(SalesInvoice::class, 'customer_id');
    }

    public function contractorInvoices(): HasMany
    {
        return $this->hasMany(SalesInvoice::class, 'contractor_id');
    }

    public function arPayments(): HasMany
    {
        return $this->hasMany(ArPayment::class, 'customer_id');
    }

    public function markupPayouts(): HasMany
    {
        return $this->hasMany(ContractorMarkupPayout::class, 'contractor_id');
    }

    public function salesReturns(): HasMany
    {
        return $this->hasMany(SalesReturn::class, 'customer_id');
    }
}
