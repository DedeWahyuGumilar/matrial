<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Support\BranchContext;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $activeBranchId = BranchContext::resolveActiveBranchId($request);

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'full_name' => $user->full_name,
                    'username' => $user->username,
                    'role' => $user->role instanceof UserRole ? $user->role->value : $user->role,
                    'is_owner' => $user->isOwner(),
                ] : null,
                'active_branch_id' => $activeBranchId,
                'active_branch' => is_int($activeBranchId)
                    ? Branch::query()->find($activeBranchId, ['id', 'code', 'name', 'thermal_paper_width', 'receipt_header_name'])
                    : null,
                'available_branches' => $user
                    ? ($user->isOwner()
                        ? Branch::query()->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name', 'thermal_paper_width'])
                        : $user->branches()->where('branches.is_active', true)->orderBy('branches.code')->get(['branches.id', 'branches.code', 'branches.name', 'branches.thermal_paper_width']))
                    : [],
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'warning' => fn () => $request->session()->get('warning'),
                'printed_invoice_id' => fn () => $request->session()->get('printed_invoice_id'),
                'printed_invoice_id' => fn () => $request->session()->get('printed_invoice_id'),
            ],
        ];
    }
}
