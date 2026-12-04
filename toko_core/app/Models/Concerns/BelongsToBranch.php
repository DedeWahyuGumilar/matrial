<?php

namespace App\Models\Concerns;

use App\Models\Branch;
use App\Models\Scopes\BranchScope;
use App\Support\BranchContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait BelongsToBranch
{
    public static function bootBelongsToBranch(): void
    {
        static::addGlobalScope(new BranchScope);

        static::creating(function (Model $model): void {
            if (empty($model->getAttribute('branch_id'))) {
                $activeBranchId = BranchContext::id();
                if ($activeBranchId !== null) {
                    $model->setAttribute('branch_id', $activeBranchId);
                }
            }
        });
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    /**
     * Bypass BranchScope (e.g. Owner consolidated multi-branch reporting).
     */
    public function scopeWithoutBranchScope(Builder $query): Builder
    {
        return $query->withoutGlobalScope(BranchScope::class);
    }

    /**
     * Query records explicitly for a specific branch ID.
     */
    public function scopeForBranch(Builder $query, int $branchId): Builder
    {
        return $query
            ->withoutGlobalScope(BranchScope::class)
            ->where($this->qualifyColumn('branch_id'), $branchId);
    }
}
