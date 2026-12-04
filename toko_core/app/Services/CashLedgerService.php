<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Enums\CashCategory;
use App\Models\CashierShift;
use App\Models\CashTransaction;
use App\Models\ContractorMarkupPayout;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

class CashLedgerService
{
    public function __construct(
        protected DocumentNumberService $documentNumberService,
    ) {}

    /**
     * Record an immutable cash inflow/outflow and atomically update account & shift balances.
     *
     * @param  array{
     *   branch_id: int,
     *   financial_account_id: int,
     *   cashier_shift_id?: int|null,
     *   transaction_type: 'IN'|'OUT',
     *   category: CashCategory|string,
     *   amount: float|int|string,
     *   reference_type?: string|null,
     *   reference_id?: int|null,
     *   notes?: string|null,
     *   created_by: int
     * }  $data
     */
    public function recordTransaction(array $data): CashTransaction
    {
        return DB::transaction(function () use ($data): CashTransaction {
            $branchId = (int) $data['branch_id'];
            $accountId = (int) $data['financial_account_id'];
            $shiftId = isset($data['cashier_shift_id']) ? (int) $data['cashier_shift_id'] : null;
            $type = strtoupper((string) $data['transaction_type']);
            $category = $data['category'] instanceof CashCategory
                ? $data['category']
                : CashCategory::from((string) $data['category']);
            $amount = round((float) $data['amount'], 2);

            if (! in_array($type, ['IN', 'OUT'], true)) {
                throw new DomainException("Tipe mutasi kas tidak valid: {$type}.");
            }

            if ($amount <= 0) {
                throw new DomainException('Nominal mutasi kas harus lebih besar dari Rp 0.');
            }

            /** @var FinancialAccount $account */
            $account = FinancialAccount::withoutBranchScope()
                ->whereKey($accountId)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $account->branch_id !== $branchId) {
                throw new DomainException('Akun keuangan tidak berasal dari cabang transaksi yang aktif.');
            }

            if (! $account->is_active) {
                throw new DomainException("Akun keuangan [{$account->name}] sedang tidak aktif.");
            }

            $currentBalance = round((float) $account->current_balance, 2);

            if ($type === 'OUT' && $currentBalance < $amount) {
                throw new DomainException(
                    sprintf(
                        'Saldo akun [%s] tidak mencukupi (Tersedia: Rp %s, Dibutuhkan: Rp %s).',
                        $account->name,
                        number_format($currentBalance, 0, ',', '.'),
                        number_format($amount, 0, ',', '.')
                    )
                );
            }

            $balanceAfter = $type === 'IN'
                ? round($currentBalance + $amount, 2)
                : round($currentBalance - $amount, 2);

            $account->update([
                'current_balance' => $balanceAfter,
            ]);

            if ($shiftId !== null) {
                /** @var CashierShift $shift */
                $shift = CashierShift::withoutBranchScope()
                    ->whereKey($shiftId)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ((int) $shift->branch_id !== $branchId) {
                    throw new DomainException('Shift kasir tidak sesuai dengan cabang transaksi.');
                }

                if ($shift->status !== 'OPEN') {
                    throw new DomainException('Shift kasir sudah ditutup dan tidak dapat menerima mutasi baru.');
                }

                // Update physical cash drawer expectation only when mutating the shift's assigned drawer
                if ((int) $shift->financial_account_id === (int) $account->id) {
                    $expectedAfter = $type === 'IN'
                        ? round((float) $shift->expected_closing_cash + $amount, 2)
                        : round((float) $shift->expected_closing_cash - $amount, 2);

                    $shift->update([
                        'expected_closing_cash' => $expectedAfter,
                    ]);
                }
            }

            return CashTransaction::withoutBranchScope()->create([
                'branch_id' => $branchId,
                'financial_account_id' => $account->id,
                'cashier_shift_id' => $shiftId,
                'transaction_type' => $type,
                'category' => $category,
                'amount' => $amount,
                'balance_after' => $balanceAfter,
                'reference_type' => $data['reference_type'] ?? null,
                'reference_id' => $data['reference_id'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => (int) $data['created_by'],
            ]);
        });
    }

    /**
     * Open a new cashier shift on a branch CASH_DRAWER account.
     */
    public function openShift(
        int $branchId,
        int $userId,
        int $financialAccountId,
        ?float $openingCash = null,
        ?string $notes = null,
    ): CashierShift {
        return DB::transaction(function () use ($branchId, $userId, $financialAccountId, $openingCash, $notes): CashierShift {
            /** @var User $user */
            $user = User::query()->findOrFail($userId);

            if (! $user->canAccessBranch($branchId)) {
                throw new DomainException('Pengguna tidak memiliki akses ke cabang ini.');
            }

            /** @var FinancialAccount $drawer */
            $drawer = FinancialAccount::withoutBranchScope()
                ->whereKey($financialAccountId)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $drawer->branch_id !== $branchId) {
                throw new DomainException('Laci kasir tidak terdaftar pada cabang ini.');
            }

            if ($drawer->account_type !== AccountType::CASH_DRAWER) {
                throw new DomainException('Shift kasir hanya dapat dibuka pada akun bertipe CASH_DRAWER (Laci Kasir).');
            }

            $userHasOpenShift = CashierShift::withoutBranchScope()
                ->where('user_id', $userId)
                ->where('status', 'OPEN')
                ->lockForUpdate()
                ->exists();

            if ($userHasOpenShift) {
                throw new DomainException('Kasir ini masih memiliki shift berstatus OPEN yang belum ditutup.');
            }

            $drawerHasOpenShift = CashierShift::withoutBranchScope()
                ->where('financial_account_id', $financialAccountId)
                ->where('status', 'OPEN')
                ->lockForUpdate()
                ->exists();

            if ($drawerHasOpenShift) {
                throw new DomainException("Laci kasir [{$drawer->name}] sedang digunakan oleh shift lain yang masih OPEN.");
            }

            $drawerBalance = round((float) $drawer->current_balance, 2);
            $effectiveOpening = $openingCash !== null ? round($openingCash, 2) : $drawerBalance;

            if ($effectiveOpening < 0) {
                throw new DomainException('Modal awal laci kasir tidak boleh negatif.');
            }

            // Keep drawer ledger synchronized if opening float differs from stored drawer balance
            $delta = round($effectiveOpening - $drawerBalance, 2);
            if (abs($delta) >= 0.01) {
                $this->recordTransaction([
                    'branch_id' => $branchId,
                    'financial_account_id' => $drawer->id,
                    'cashier_shift_id' => null,
                    'transaction_type' => $delta > 0 ? 'IN' : 'OUT',
                    'category' => CashCategory::OWNER_DRAW_INJECT,
                    'amount' => abs($delta),
                    'reference_type' => 'cashier_shifts_opening_sync',
                    'reference_id' => null,
                    'notes' => 'Penyesuaian modal awal buka shift laci kasir',
                    'created_by' => $userId,
                ]);
            }

            return CashierShift::withoutBranchScope()->create([
                'branch_id' => $branchId,
                'user_id' => $userId,
                'financial_account_id' => $drawer->id,
                'opened_at' => now(),
                'opening_cash' => $effectiveOpening,
                'expected_closing_cash' => $effectiveOpening,
                'status' => 'OPEN',
                'notes' => $notes,
            ]);
        });
    }

    /**
     * Close an active cashier shift and calculate cash discrepancy (selisih fisik laci).
     */
    public function closeShift(int $shiftId, float $actualClosingCash, ?string $notes = null): CashierShift
    {
        return DB::transaction(function () use ($shiftId, $actualClosingCash, $notes): CashierShift {
            if ($actualClosingCash < 0) {
                throw new DomainException('Nominal uang fisik tutup kasir tidak boleh negatif.');
            }

            /** @var CashierShift $shift */
            $shift = CashierShift::withoutBranchScope()
                ->whereKey($shiftId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($shift->status !== 'OPEN') {
                throw new DomainException('Shift kasir ini sudah berstatus CLOSED.');
            }

            $actual = round($actualClosingCash, 2);
            $expected = round((float) $shift->expected_closing_cash, 2);
            $difference = round($actual - $expected, 2);

            $mergedNotes = $notes !== null && $notes !== ''
                ? ($shift->notes ? $shift->notes."\n".$notes : $notes)
                : $shift->notes;

            $shift->update([
                'closed_at' => now(),
                'actual_closing_cash' => $actual,
                'difference_amount' => $difference,
                'status' => 'CLOSED',
                'notes' => $mergedNotes,
            ]);

            return $shift->refresh();
        });
    }

    /**
     * Record operational cash-out (fuel, electricity, meals, etc.).
     */
    public function recordOperationalExpense(
        int $branchId,
        int $financialAccountId,
        float $amount,
        int $createdBy,
        string $notes,
        ?int $cashierShiftId = null,
    ): CashTransaction {
        return $this->recordTransaction([
            'branch_id' => $branchId,
            'financial_account_id' => $financialAccountId,
            'cashier_shift_id' => $cashierShiftId,
            'transaction_type' => 'OUT',
            'category' => CashCategory::OPERATIONAL_EXPENSE,
            'amount' => $amount,
            'reference_type' => 'operational_expense',
            'reference_id' => null,
            'notes' => $notes,
            'created_by' => $createdBy,
        ]);
    }

    /**
     * Record Owner capital injection (IN) or profit draw (OUT). Restricted to OWNER role.
     */
    public function recordOwnerCapitalMutation(
        int $branchId,
        int $financialAccountId,
        string $transactionType,
        float $amount,
        int $ownerUserId,
        string $notes,
    ): CashTransaction {
        /** @var User $user */
        $user = User::query()->findOrFail($ownerUserId);

        if (! $user->isOwner()) {
            throw new DomainException('Hanya pengguna dengan role OWNER yang dapat melakukan setor modal / tarik profit.');
        }

        return $this->recordTransaction([
            'branch_id' => $branchId,
            'financial_account_id' => $financialAccountId,
            'cashier_shift_id' => null,
            'transaction_type' => $transactionType,
            'category' => CashCategory::OWNER_DRAW_INJECT,
            'amount' => $amount,
            'reference_type' => 'owner_capital',
            'reference_id' => null,
            'notes' => $notes,
            'created_by' => $ownerUserId,
        ]);
    }

    /**
     * Disburse accumulated Contractor Up-Price (Selisih Nota Pemborong) and log in cash_transactions.
     */
    public function payoutContractorMarkup(
        int $branchId,
        int $contractorId,
        int $financialAccountId,
        float $amount,
        string $paymentMethod,
        int $createdBy,
        ?int $cashierShiftId = null,
        ?string $notes = null,
    ): ContractorMarkupPayout {
        return DB::transaction(function () use (
            $branchId,
            $contractorId,
            $financialAccountId,
            $amount,
            $paymentMethod,
            $createdBy,
            $cashierShiftId,
            $notes
        ): ContractorMarkupPayout {
            $payoutAmount = round($amount, 2);
            if ($payoutAmount <= 0) {
                throw new DomainException('Nominal pencairan komisi/up-price pemborong harus lebih dari Rp 0.');
            }

            if (! in_array($paymentMethod, ['CASH', 'TRANSFER'], true)) {
                throw new DomainException('Metode pencairan pemborong harus CASH atau TRANSFER.');
            }

            /** @var Customer $contractor */
            $contractor = Customer::query()
                ->whereKey($contractorId)
                ->lockForUpdate()
                ->firstOrFail();

            $availableMarkup = round((float) $contractor->markup_payable_balance, 2);
            if ($availableMarkup < $payoutAmount) {
                throw new DomainException(
                    sprintf(
                        'Saldo titipan up-price pemborong [%s] tidak mencukupi (Siap cair: Rp %s, Diminta: Rp %s).',
                        $contractor->name,
                        number_format($availableMarkup, 0, ',', '.'),
                        number_format($payoutAmount, 0, ',', '.')
                    )
                );
            }

            $payoutNumber = $this->documentNumberService->generate(
                'CMP',
                'contractor_markup_payouts',
                'payout_number',
                $branchId
            );

            $payout = ContractorMarkupPayout::withoutBranchScope()->create([
                'branch_id' => $branchId,
                'payout_number' => $payoutNumber,
                'contractor_id' => $contractor->id,
                'financial_account_id' => $financialAccountId,
                'cashier_shift_id' => $cashierShiftId,
                'payout_date' => now(),
                'amount' => $payoutAmount,
                'payment_method' => $paymentMethod,
                'notes' => $notes,
                'created_by' => $createdBy,
            ]);

            $contractor->update([
                'markup_payable_balance' => round($availableMarkup - $payoutAmount, 2),
            ]);

            $this->recordTransaction([
                'branch_id' => $branchId,
                'financial_account_id' => $financialAccountId,
                'cashier_shift_id' => $cashierShiftId,
                'transaction_type' => 'OUT',
                'category' => CashCategory::CONTRACTOR_PAYOUT,
                'amount' => $payoutAmount,
                'reference_type' => 'contractor_markup_payouts',
                'reference_id' => $payout->id,
                'notes' => $notes ?: "Pencairan selisih nota pemborong {$contractor->name} ({$payoutNumber})",
                'created_by' => $createdBy,
            ]);

            return $payout;
        });
    }
}
