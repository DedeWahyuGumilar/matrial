<?php

namespace App\Http\Controllers;

use App\Enums\AccountType;
use App\Models\CashierShift;
use App\Models\CashTransaction;
use App\Models\FinancialAccount;
use App\Services\CashLedgerService;
use App\Support\BranchContext;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CashierShiftController extends Controller
{
    public function __construct(
        protected CashLedgerService $cashLedgerService,
    ) {}

    public function index(Request $request): Response
    {
        $branchId = BranchContext::resolveActiveBranchId($request);
        if (! is_int($branchId)) {
            $branchId = $request->user()->defaultBranchId() ?? abort(403, 'Cabang tidak ditemukan.');
            $request->session()->put('active_branch_id', $branchId);
        }

        $openShift = CashierShift::forBranch($branchId)
            ->where('user_id', $request->user()->id)
            ->where('status', 'OPEN')
            ->with('financialAccount:id,name,current_balance')
            ->first();

        $shiftTransactions = $openShift
            ? CashTransaction::forBranch($branchId)
                ->with('financialAccount:id,name,account_type')
                ->where('cashier_shift_id', $openShift->id)
                ->orderByDesc('id')
                ->get()
            : collect();

        $drawers = FinancialAccount::forBranch($branchId)
            ->where('account_type', AccountType::CASH_DRAWER)
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'name', 'current_balance']);

        $closedShifts = CashierShift::forBranch($branchId)
            ->with(['user:id,full_name', 'financialAccount:id,name'])
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        return Inertia::render('Shifts/Index', [
            'openShift' => $openShift,
            'shiftTransactions' => $shiftTransactions,
            'drawers' => $drawers,
            'closedShifts' => $closedShifts,
        ]);
    }

    public function open(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'financial_account_id' => ['required', 'integer', 'exists:financial_accounts,id'],
            'opening_cash' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $branchId = BranchContext::resolveActiveBranchId($request);
        if (! is_int($branchId)) {
            throw ValidationException::withMessages([
                'financial_account_id' => 'Pilih satu cabang spesifik terlebih dahulu sebelum membuka shift kasir.',
            ]);
        }

        try {
            $this->cashLedgerService->openShift(
                branchId: $branchId,
                userId: (int) $request->user()->id,
                financialAccountId: (int) $validated['financial_account_id'],
                openingCash: isset($validated['opening_cash']) ? (float) $validated['opening_cash'] : null,
                notes: $validated['notes'] ?? null,
            );
        } catch (DomainException $e) {
            throw ValidationException::withMessages([
                'shift' => $e->getMessage(),
            ]);
        }

        return back()->with('success', 'Shift kasir berhasil dibuka.');
    }

    public function close(Request $request, int $shiftId): RedirectResponse
    {
        $validated = $request->validate([
            'actual_closing_cash' => ['required', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $this->cashLedgerService->closeShift(
                shiftId: $shiftId,
                actualClosingCash: (float) $validated['actual_closing_cash'],
                notes: $validated['notes'] ?? null,
            );
        } catch (DomainException $e) {
            throw ValidationException::withMessages([
                'shift' => $e->getMessage(),
            ]);
        }

        return back()->with('success', 'Shift kasir berhasil ditutup.');
    }

    public function operationalExpense(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'financial_account_id' => ['required', 'integer', 'exists:financial_accounts,id'],
            'cashier_shift_id' => ['nullable', 'integer', 'exists:cashier_shifts,id'],
            'amount' => ['required', 'numeric', 'min:1'],
            'notes' => ['required', 'string', 'max:500'],
        ]);

        $branchId = BranchContext::resolveActiveBranchId($request);
        if (! is_int($branchId)) {
            throw ValidationException::withMessages([
                'amount' => 'Pilih cabang spesifik terlebih dahulu.',
            ]);
        }

        try {
            $this->cashLedgerService->recordOperationalExpense(
                branchId: $branchId,
                financialAccountId: (int) $validated['financial_account_id'],
                amount: (float) $validated['amount'],
                createdBy: (int) $request->user()->id,
                notes: $validated['notes'],
                cashierShiftId: ! empty($validated['cashier_shift_id']) ? (int) $validated['cashier_shift_id'] : null,
            );
        } catch (DomainException $e) {
            throw ValidationException::withMessages([
                'expense' => $e->getMessage(),
            ]);
        }

        return back()->with('success', 'Pengeluaran operasional berhasil dicatat ke buku kas.');
    }
}
