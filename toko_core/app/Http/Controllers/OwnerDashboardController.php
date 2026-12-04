<?php

namespace App\Http\Controllers;

use App\Services\CashLedgerService;
use App\Services\OwnerReportService;
use App\Support\BranchContext;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class OwnerDashboardController extends Controller
{
    public function __construct(
        protected OwnerReportService $reportService,
        protected CashLedgerService $cashLedgerService,
    ) {}

    public function index(Request $request): Response
    {
        $resolvedBranch = BranchContext::resolveActiveBranchId($request);
        $branchFilter = is_int($resolvedBranch) ? $resolvedBranch : null;

        $report = $this->reportService->buildDashboard(
            branchId: $branchFilter,
            dateFrom: $request->query('date_from'),
            dateTo: $request->query('date_to'),
        );

        return Inertia::render('Owner/Dashboard', $report);
    }

    public function recordCapitalMutation(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'financial_account_id' => ['required', 'integer', 'exists:financial_accounts,id'],
            'transaction_type' => ['required', 'in:IN,OUT'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'notes' => ['required', 'string', 'max:500'],
        ]);

        try {
            $this->cashLedgerService->recordOwnerCapitalMutation(
                branchId: (int) $validated['branch_id'],
                financialAccountId: (int) $validated['financial_account_id'],
                transactionType: $validated['transaction_type'],
                amount: (float) $validated['amount'],
                ownerUserId: (int) $request->user()->id,
                notes: $validated['notes'],
            );
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['capital' => $e->getMessage()]);
        }

        return back()->with('success', 'Mutasi modal / penarikan profit Owner berhasil dicatat.');
    }
}
