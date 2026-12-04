<?php

namespace App\Services;

use App\Enums\CashCategory;
use App\Models\ArPayment;
use App\Models\ArPaymentAllocation;
use App\Models\Customer;
use App\Models\SalesInvoice;
use DomainException;
use Illuminate\Support\Facades\DB;

class ArPaymentService
{
    public function __construct(
        protected DocumentNumberService $documentNumberService,
        protected CashLedgerService $cashLedgerService,
    ) {}

    /**
     * Record a lump-sum or single-invoice AR (Kasbon) payment split across one or more invoices.
     * Automatically credits Contractor Up-Price (`markup_payable_balance`) when an invoice becomes `PAID`.
     *
     * @param  array{
     *   branch_id: int,
     *   customer_id: int,
     *   financial_account_id?: int|null,
     *   cashier_shift_id?: int|null,
     *   amount: float|int|string,
     *   payment_method: 'CASH'|'TRANSFER'|'GIRO'|'DEPOSIT_USE',
     *   reference_no?: string|null,
     *   notes?: string|null,
     *   allocations?: array<int, array{sales_invoice_id: int, allocated_amount: float|int|string}>,
     *   created_by: int
     * }  $payload
     */
    public function payCustomerAr(array $payload): ArPayment
    {
        return DB::transaction(function () use ($payload): ArPayment {
            $branchId = (int) $payload['branch_id'];
            $customerId = (int) $payload['customer_id'];
            $accountId = ! empty($payload['financial_account_id']) ? (int) $payload['financial_account_id'] : null;
            $shiftId = ! empty($payload['cashier_shift_id']) ? (int) $payload['cashier_shift_id'] : null;
            $amount = round((float) $payload['amount'], 2);
            $method = strtoupper((string) ($payload['payment_method'] ?? 'CASH'));
            $createdBy = (int) $payload['created_by'];

            if ($amount <= 0) {
                throw new DomainException('Nominal pelunasan kasbon harus lebih dari Rp 0.');
            }

            if (! in_array($method, ['CASH', 'TRANSFER', 'GIRO', 'DEPOSIT_USE'], true)) {
                throw new DomainException("Metode pembayaran kasbon tidak valid: {$method}.");
            }

            /** @var Customer $customer */
            $customer = Customer::query()->whereKey($customerId)->lockForUpdate()->firstOrFail();

            $currentAr = round((float) $customer->current_ar_balance, 2);
            if ($amount > $currentAr + 0.009) {
                throw new DomainException(
                    sprintf(
                        'Nominal pembayaran (Rp %s) melebihi total utang kasbon pelanggan [%s] (Rp %s).',
                        number_format($amount, 0, ',', '.'),
                        $customer->name,
                        number_format($currentAr, 0, ',', '.')
                    )
                );
            }

            // Resolve explicit invoice allocations or auto-FIFO oldest unpaid invoices
            $allocationsInput = $payload['allocations'] ?? [];
            $resolvedAllocations = [];

            if (! empty($allocationsInput)) {
                $sumAllocated = 0.0;
                $invoiceIds = array_map(fn ($row) => (int) $row['sales_invoice_id'], $allocationsInput);
                sort($invoiceIds);

                $lockedInvoices = SalesInvoice::withoutBranchScope()
                    ->whereIn('id', $invoiceIds)
                    ->where('customer_id', $customer->id)
                    ->where('status', 'COMPLETED')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                foreach ($allocationsInput as $allocRow) {
                    $invId = (int) $allocRow['sales_invoice_id'];
                    $allocAmt = round((float) $allocRow['allocated_amount'], 2);
                    if ($allocAmt <= 0) {
                        continue;
                    }

                    /** @var SalesInvoice|null $invoice */
                    $invoice = $lockedInvoices->get($invId);
                    if (! $invoice) {
                        throw new DomainException("Nota penjualan #{$invId} tidak ditemukan untuk pelanggan ini.");
                    }

                    $remainingInvoiceAr = $this->effectiveRemainingInvoiceAr($invoice);
                    if ($allocAmt > $remainingInvoiceAr + 0.009) {
                        throw new DomainException(
                            "Alokasi untuk nota {$invoice->invoice_number} melebihi sisa utang nota (Rp ".number_format($remainingInvoiceAr, 0, ',', '.').').'
                        );
                    }

                    $resolvedAllocations[] = [
                        'invoice' => $invoice,
                        'allocated_amount' => $allocAmt,
                    ];
                    $sumAllocated = round($sumAllocated + $allocAmt, 2);
                }

                if (abs($sumAllocated - $amount) >= 0.01) {
                    throw new DomainException('Total alokasi nota harus sama persis dengan nominal pembayaran kasbon.');
                }
            } else {
                // Auto-FIFO across oldest UNPAID / PARTIAL invoices of this customer
                $openInvoices = SalesInvoice::withoutBranchScope()
                    ->where('customer_id', $customer->id)
                    ->where('status', 'COMPLETED')
                    ->whereIn('payment_status', ['UNPAID', 'PARTIAL'])
                    ->orderBy('invoice_date', 'asc')
                    ->orderBy('id', 'asc')
                    ->lockForUpdate()
                    ->get();

                $remainingToAllocate = $amount;

                foreach ($openInvoices as $invoice) {
                    if ($remainingToAllocate <= 0) {
                        break;
                    }

                    $remainingInvoiceAr = $this->effectiveRemainingInvoiceAr($invoice);
                    if ($remainingInvoiceAr <= 0) {
                        continue;
                    }

                    $allocAmt = min($remainingToAllocate, $remainingInvoiceAr);
                    $resolvedAllocations[] = [
                        'invoice' => $invoice,
                        'allocated_amount' => $allocAmt,
                    ];
                    $remainingToAllocate = round($remainingToAllocate - $allocAmt, 2);
                }

                if ($remainingToAllocate >= 0.01) {
                    throw new DomainException('Tidak ditemukan sisa tagihan nota kasbon yang cukup untuk dialokasikan.');
                }
            }

            $paymentNumber = $this->documentNumberService->generate('ARP', 'ar_payments', 'payment_number', $branchId);

            if ($method === 'DEPOSIT_USE') {
                $depositBal = round((float) $customer->deposit_balance, 2);
                if ($depositBal < $amount) {
                    throw new DomainException('Saldo deposit pelanggan tidak mencukupi untuk pelunasan kasbon.');
                }
                $customer->deposit_balance = round($depositBal - $amount, 2);
                $accountId = null;
            }

            $arPayment = ArPayment::withoutBranchScope()->create([
                'branch_id' => $branchId,
                'payment_number' => $paymentNumber,
                'customer_id' => $customer->id,
                'financial_account_id' => $accountId,
                'cashier_shift_id' => $shiftId,
                'payment_date' => now(),
                'amount' => $amount,
                'payment_method' => $method,
                'reference_no' => $payload['reference_no'] ?? null,
                'notes' => $payload['notes'] ?? null,
                'created_by' => $createdBy,
            ]);

            if ($method !== 'DEPOSIT_USE') {
                if ($accountId === null) {
                    throw new DomainException("Akun keuangan wajib dipilih untuk pelunasan kasbon via {$method}.");
                }

                $this->cashLedgerService->recordTransaction([
                    'branch_id' => $branchId,
                    'financial_account_id' => $accountId,
                    'cashier_shift_id' => $shiftId,
                    'transaction_type' => 'IN',
                    'category' => CashCategory::AR_PAYMENT,
                    'amount' => $amount,
                    'reference_type' => 'ar_payments',
                    'reference_id' => $arPayment->id,
                    'notes' => $payload['notes'] ?? "Pelunasan kasbon {$customer->name} ({$paymentNumber})",
                    'created_by' => $createdBy,
                ]);
            }

            $customer->current_ar_balance = max(0.0, round($currentAr - $amount, 2));
            $customer->save();

            // Apply allocations & unlock Contractor Up-Price when invoice transitions to PAID
            foreach ($resolvedAllocations as $entry) {
                /** @var SalesInvoice $invoice */
                $invoice = $entry['invoice'];
                $allocAmt = $entry['allocated_amount'];
                $wasPaidBefore = $invoice->payment_status === 'PAID';

                ArPaymentAllocation::query()->create([
                    'ar_payment_id' => $arPayment->id,
                    'sales_invoice_id' => $invoice->id,
                    'allocated_amount' => $allocAmt,
                ]);

                $newPaidAmount = round((float) $invoice->paid_amount + $allocAmt, 2);
                $effectiveBill = $this->effectiveNetInvoiceBill($invoice);
                $newPaymentStatus = ($newPaidAmount + 0.009 >= $effectiveBill) ? 'PAID' : 'PARTIAL';

                $invoice->update([
                    'paid_amount' => $newPaidAmount,
                    'payment_status' => $newPaymentStatus,
                ]);

                if (! $wasPaidBefore && $newPaymentStatus === 'PAID' && $invoice->contractor_id) {
                    $returnedMarkupDeduction = (float) $invoice->returns()->sum('contractor_markup_deduction');
                    $netMarkupToCredit = max(
                        0.0,
                        round((float) $invoice->contractor_markup_total - $returnedMarkupDeduction, 2)
                    );

                    if ($netMarkupToCredit > 0) {
                        /** @var Customer $contractor */
                        $contractor = Customer::query()
                            ->whereKey($invoice->contractor_id)
                            ->lockForUpdate()
                            ->firstOrFail();

                        $contractor->update([
                            'markup_payable_balance' => round((float) $contractor->markup_payable_balance + $netMarkupToCredit, 2),
                        ]);
                    }
                }
            }

            return $arPayment->load(['allocations.salesInvoice', 'customer']);
        });
    }

    /**
     * Effective net invoice bill after any DEDUCT_AR returns applied against that invoice.
     */
    protected function effectiveNetInvoiceBill(SalesInvoice $invoice): float
    {
        $deductedByArReturns = (float) $invoice->returns()
            ->where('settlement_type', 'DEDUCT_AR')
            ->sum('total_refund_amount');

        return max(0.0, round((float) $invoice->grand_total - $deductedByArReturns, 2));
    }

    protected function effectiveRemainingInvoiceAr(SalesInvoice $invoice): float
    {
        return max(0.0, round($this->effectiveNetInvoiceBill($invoice) - (float) $invoice->paid_amount, 2));
    }
}
