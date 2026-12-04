<?php

namespace App\Models;

use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Hash;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    protected $table = 'users';

    /**
     * Disable remember_token column as schema uses strict 35-table DDL.
     */
    protected $rememberTokenName = '';

    protected $fillable = [
        'full_name',
        'username',
        'password_hash',
        'pin_code_hash',
        'role',
        'is_active',
    ];

    protected $hidden = [
        'password_hash',
        'pin_code_hash',
    ];

    protected function casts(): array
    {
        return [
            'password_hash' => 'hashed',
            'role' => UserRole::class,
            'is_active' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * Map Laravel authentication password column to password_hash.
     */
    public function getAuthPasswordName(): string
    {
        return 'password_hash';
    }

    public function isOwner(): bool
    {
        return $this->role === UserRole::OWNER;
    }

    public function isKasir(): bool
    {
        return $this->role === UserRole::KASIR;
    }

    public function isAdminGudang(): bool
    {
        return $this->role === UserRole::ADMIN_GUDANG;
    }

    public function isSupir(): bool
    {
        return $this->role === UserRole::SUPIR;
    }

    public function verifyPin(string $plainPin): bool
    {
        if (empty($this->pin_code_hash)) {
            return false;
        }

        return Hash::check($plainPin, $this->pin_code_hash);
    }

    public function canAccessBranch(int $branchId): bool
    {
        if ($this->isOwner()) {
            return true;
        }

        return $this->userBranches()->where('branch_id', $branchId)->exists();
    }

    public function defaultBranchId(): ?int
    {
        $default = $this->userBranches()
            ->orderByDesc('is_default')
            ->orderBy('branch_id')
            ->value('branch_id');

        if ($default !== null) {
            return (int) $default;
        }

        if ($this->isOwner()) {
            $firstBranch = Branch::query()->where('is_active', true)->orderBy('id')->value('id');

            return $firstBranch !== null ? (int) $firstBranch : null;
        }

        return null;
    }

    public function userBranches(): HasMany
    {
        return $this->hasMany(UserBranch::class, 'user_id');
    }

    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'user_branches', 'user_id', 'branch_id')
            ->withPivot('is_default');
    }

    public function cashierShifts(): HasMany
    {
        return $this->hasMany(CashierShift::class, 'user_id');
    }
}
