<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\BranchContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AuthController extends Controller
{
    public function showLogin(): Response
    {
        return Inertia::render('Auth/Login');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        /** @var User|null $user */
        $user = User::query()
            ->where('username', $credentials['username'])
            ->first();

        if (! $user || ! $user->is_active || ! Hash::check($credentials['password'], $user->password_hash)) {
            throw ValidationException::withMessages([
                'username' => 'Username atau password salah, atau akun tidak aktif.',
            ]);
        }

        Auth::login($user);
        $request->session()->regenerate();

        $defaultBranchId = $user->defaultBranchId();
        if ($defaultBranchId !== null) {
            $request->session()->put('active_branch_id', $defaultBranchId);
        }

        return redirect()->intended(route('home'));
    }

    public function switchBranch(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $target = $validated['branch_id'];

        if ($target === BranchContext::ALL_BRANCHES) {
            if (! $user->isOwner()) {
                abort(403, 'Hanya OWNER yang dapat mengaktifkan mode konsolidasi semua cabang.');
            }
            $request->session()->put('active_branch_id', BranchContext::ALL_BRANCHES);

            return back()->with('success', 'Mode konsolidasi Semua Cabang diaktifkan.');
        }

        $branchId = (int) $target;
        if (! $user->canAccessBranch($branchId)) {
            abort(403, 'Anda tidak memiliki akses ke cabang tersebut.');
        }

        $request->session()->put('active_branch_id', $branchId);

        return back()->with('success', 'Cabang aktif berhasil diganti.');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
