<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class BranchContext
{
    public const ALL_BRANCHES = 'ALL';

    protected static int|string|null $overrideBranchId = null;

    protected static bool $hasOverride = false;

    /**
     * Override active branch in CLI, queue jobs, or tests.
     */
    public static function set(int|string|null $branchId): void
    {
        self::$overrideBranchId = $branchId;
        self::$hasOverride = true;
    }

    /**
     * Enable consolidated multi-branch mode (for Owner reports).
     */
    public static function setAll(): void
    {
        self::set(self::ALL_BRANCHES);
    }

    /**
     * Clear programmatic override and revert to session/auth resolution.
     */
    public static function clear(): void
    {
        self::$overrideBranchId = null;
        self::$hasOverride = false;
    }

    /**
     * Resolve active branch ID ('ALL', int branch_id, or null).
     */
    public static function resolveActiveBranchId(?Request $request = null): int|string|null
    {
        if (self::$hasOverride) {
            return self::$overrideBranchId;
        }

        // Fall back to the current HTTP request (also works inside feature tests and is a no-op for CLI/queue)
        $request ??= app()->bound('request') ? app('request') : null;

        /** @var User|null $user */
        $user = Auth::user() ?? $request?->user();

        $sessionBranch = null;
        if ($request && $request->hasSession()) {
            $sessionBranch = $request->session()->get('active_branch_id');
        }

        if ($sessionBranch === self::ALL_BRANCHES && $user?->isOwner()) {
            return self::ALL_BRANCHES;
        }

        if (is_numeric($sessionBranch) && (int) $sessionBranch > 0) {
            $branchId = (int) $sessionBranch;

            if (! $user || $user->isOwner() || $user->canAccessBranch($branchId)) {
                return $branchId;
            }
        }

        return $user?->defaultBranchId();
    }

    /**
     * Return integer branch ID when a specific branch is active, or null otherwise.
     */
    public static function id(): ?int
    {
        $resolved = self::resolveActiveBranchId();

        return is_int($resolved) ? $resolved : null;
    }
}
