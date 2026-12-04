<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Branch extends Model
{
    protected $table = 'branches';

    protected $fillable = [
        'code',
        'name',
        'receipt_header_name',
        'receipt_address',
        'receipt_phone',
        'receipt_footer_text',
        'thermal_paper_width',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'thermal_paper_width' => 'integer',
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function userBranches(): HasMany
    {
        return $this->hasMany(UserBranch::class, 'branch_id');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_branches', 'branch_id', 'user_id')
            ->withPivot('is_default');
    }

    public function warehouses(): HasMany
    {
        return $this->hasMany(Warehouse::class, 'branch_id')->withoutGlobalScopes();
    }

    public function financialAccounts(): HasMany
    {
        return $this->hasMany(FinancialAccount::class, 'branch_id')->withoutGlobalScopes();
    }

    public function cashierShifts(): HasMany
    {
        return $this->hasMany(CashierShift::class, 'branch_id')->withoutGlobalScopes();
    }

    public function salesInvoices(): HasMany
    {
        return $this->hasMany(SalesInvoice::class, 'branch_id')->withoutGlobalScopes();
    }

    public function deliveryOrders(): HasMany
    {
        return $this->hasMany(DeliveryOrder::class, 'branch_id')->withoutGlobalScopes();
    }

    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class, 'branch_id')->withoutGlobalScopes();
    }

    public function purchaseReceipts(): HasMany
    {
        return $this->hasMany(PurchaseReceipt::class, 'branch_id')->withoutGlobalScopes();
    }

    public function cashTransactions(): HasMany
    {
        return $this->hasMany(CashTransaction::class, 'branch_id')->withoutGlobalScopes();
    }
}
