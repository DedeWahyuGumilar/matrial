<?php

namespace App\Models\Scopes;

use App\Models\User;
use App\Support\BranchContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

class BranchScope implements Scope
{
    /**
     * Apply the branch isolation scope to a given Eloquent query builder.
     */
    public function apply(Builder $builder, Model $model): void
    {
        $activeBranch = BranchContext::resolveActiveBranchId();

        // Consolidated multi-branch mode (Owner only)
        if ($activeBranch === BranchContext::ALL_BRANCHES) {
            return;
        }

        if (is_int($activeBranch)) {
            $builder->where($model->qualifyColumn('branch_id'), $activeBranch);

            return;
        }

        // Extra safety net: if a non-owner user is authenticated without an active branch in session,
        // restrict strictly to their assigned branches so cross-branch data never leaks.
        /** @var User|null $user */
        $user = Auth::user();
        if ($user && ! $user->isOwner()) {
            $assignedBranchIds = $user->userBranches()->pluck('branch_id')->all();
            $builder->whereIn($model->qualifyColumn('branch_id'), $assignedBranchIds ?: [0]);
        }
    }
}
