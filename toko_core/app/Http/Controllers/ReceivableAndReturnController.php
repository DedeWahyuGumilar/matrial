<?php

namespace App\Http\Controllers;

use App\Models\ArPayment;
use App\Models\CashierShift;
use App\Models\ContractorMarkupPayout;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\SalesInvoice;
use App\Models\SalesReturn;
use App\Models\Warehouse;
use App\Services\ArPaymentService;
use App\Services\CashLedgerService;
use App\Services\SalesReturnService;
use App\Support\BranchContext;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ReceivableAndReturnController extends Controller
{
    public function __construct(
        protected ArPaymentService $arPaymentService,
        protected CashLedgerService $cashLedgerService,
        protected SalesReturnService $salesReturnService,
    ) {}

    public function index(Request $request): Response
    {
        $branchId = $this->requireBranchId($request);

        $customers = Customer::query()
            ->where('is_active', true)
            ->orderByDesc('current_ar_balance')
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'tier', 'credit_limit', 'current_ar_balance', 'deposit_balance', 'markup_payable_balance']);

        $unpaidInvoices = SalesInvoice::withoutBranchScope()
            ->with(['branch:id,code', 'customer:id,name', 'returns'])
            ->where('status', 'COMPLETED')
            ->whereIn('payment_status', ['UNPAID', 'PARTIAL'])
            ->orderBy('invoice_date')
            ->get()
            ->map(function (SalesInvoice $inv) {
                $arReturnDeducted = (float) $inv->returns->where('settlement_type', 'DEDUCT_AR')->sum('total_refund_amount');
                $effectiveBill = max(0.0, round((float) $inv->grand_total - $arReturnDeducted, 2));
                $remainingAr = max(0.0, round($effectiveBill - (float) $inv->paid_amount, 2));

                return [
                    'id' => $inv->id,
                    'branch_code' => $inv->branch?->code,
                    'invoice_number' => $inv->invoice_number,
                    'customer_id' => $inv->customer_id,
                    'customer_name' => $inv->customer?->name,
                    'invoice_date' => $inv->invoice_date?->format('d/m/Y'),
                    'due_date' => $inv->due_date?->format('d/m/Y'),
                    'grand_total' => (float) $inv->grand_total,
                    'paid_amount' => (float) $inv->paid_amount,
                    'remaining_ar' => $remainingAr,
                    'payment_status' => $inv->payment_status,
                ];
            })
            ->filter(fn ($row) => $row['remaining_ar'] > 0.009)
            ->values();

        // Branch completed invoices eligible for project sales return
        $returnableInvoices = SalesInvoice::forBranch($branchId)
            ->where('status', 'COMPLETED')
            ->with([
                'customer:id,name',
                'contractor:id,name',
                'items.product:id,short_code,name,base_unit_id',
                'items.product.baseUnit:id,code',
                'items.productUom.unit:id,code',
                'items.salesReturnItems',
            ])
            ->orderByDesc('id')
            ->limit(40)
            ->get()
            ->map(fn (SalesInvoice $inv) => [
                'id' => $inv->id,
                'invoice_number' => $inv->invoice_number,
                'customer_id' => $inv->customer_id,
                'customer_name' => $inv->customer?->name,
                'contractor_name' => $inv->contractor?->name,
                'payment_status' => $inv->payment_status,
                'grand_total' => (float) $inv->grand_total,
                'items' => $inv->items->map(function ($it) {
                    $alreadyRetBase = (float) $it->salesReturnItems->sum('base_qty');
                    $maxRetBase = max(0.0, round((float) $it->base_qty - $alreadyRetBase, 4));
                    $rate = max(0.0001, (float) $it->conversion_rate);

                    return [
                        'id' => $it->id,
                        'product_name' => $it->product?->name,
                        'short_code' => $it->product?->short_code,
                        'unit_code' => $it->productUom?->unit?->code,
                        'conversion_rate' => (float) $it->conversion_rate,
                        'printed_unit_price' => (float) $it->printed_unit_price,
                        'max_return_uom_qty' => round($maxRetBase / $rate, 4),
                        'max_return_base_qty' => $maxRetBase,
                    ];
                })->filter(fn ($i) => $i['max_return_base_qty'] > 0.0001)->values()->all(),
            ])
            ->filter(fn ($inv) => count($inv['items']) > 0)
            ->values();

        $financialAccounts = FinancialAccount::forBranch($branchId)
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'name', 'account_type']);

        $warehouses = Warehouse::forBranch($branchId)->where('is_active', true)->orderBy('id')->get(['id', 'code', 'name']);

        $recentArPayments = ArPayment::forBranch($branchId)
            ->with(['customer:id,name', 'allocations.salesInvoice:id,invoice_number'])
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        $recentPayouts = ContractorMarkupPayout::forBranch($branchId)
            ->with(['contractor:id,name', 'financialAccount:id,name'])
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        $recentReturns = SalesReturn::forBranch($branchId)
            ->with(['salesInvoice:id,invoice_number', 'customer:id,name', 'items.product:id,short_code,name'])
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        return Inertia::render('Receivables/Index', [
            'customers' => $customers,
            'unpaidInvoices' => $unpaidInvoices,
            'returnableInvoices' => $returnableInvoices,
            'financialAccounts' => $financialAccounts,
            'warehouses' => $warehouses,
            'recentArPayments' => $recentArPayments,
            'recentPayouts' => $recentPayouts,
            'recentReturns' => $recentReturns,
        ]);
    }

    public function payAr(Request $request): RedirectResponse
    {
        $branchId = $this->requireBranchId($request);
        $user = $request->user();

        $validated = $request->validate([
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'payment_method' => ['required', 'in:CASH,TRANSFER,GIRO,DEPOSIT_USE'],
            'financial_account_id' => ['nullable', 'integer', 'exists:financial_accounts,id'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'reference_no' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
            'allocations' => ['nullable', 'array'],
            'allocations.*.sales_invoice_id' => ['required', 'integer', 'exists:sales_invoices,id'],
            'allocations.*.allocated_amount' => ['required', 'numeric', 'gt:0'],
        ]);

        $shiftId = CashierShift::forBranch($branchId)
            ->where('user_id', $user->id)
            ->where('status', 'OPEN')
            ->value('id');

        try {
            $arPayment = $this->arPaymentService->payCustomerAr([
                ...$validated,
                'branch_id' => $branchId,
                'cashier_shift_id' => $shiftId ? (int) $shiftId : null,
                'created_by' => (int) $user->id,
            ]);
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['ar' => $e->getMessage()]);
        }

        return back()->with('success', "Pelunasan kasbon {$arPayment->payment_number} berhasil dicatat.");
    }

    public function payoutContractor(Request $request): RedirectResponse
    {
        $branchId = $this->requireBranchId($request);
        $user = $request->user();

        $validated = $request->validate([
            'contractor_id' => ['required', 'integer', 'exists:customers,id'],
            'financial_account_id' => ['required', 'integer', 'exists:financial_accounts,id'],
            'payment_method' => ['required', 'in:CASH,TRANSFER'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $shiftId = CashierShift::forBranch($branchId)
            ->where('user_id', $user->id)
            ->where('status', 'OPEN')
            ->value('id');

        try {
            $payout = $this->cashLedgerService->payoutContractorMarkup(
                branchId: $branchId,
                contractorId: (int) $validated['contractor_id'],
                financialAccountId: (int) $validated['financial_account_id'],
                amount: (float) $validated['amount'],
                paymentMethod: $validated['payment_method'],
                createdBy: (int) $user->id,
                cashierShiftId: $shiftId ? (int) $shiftId : null,
                notes: $validated['notes'] ?? null,
            );
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['payout' => $e->getMessage()]);
        }

        return back()->with('success', "Pencairan up-price pemborong {$payout->payout_number} berhasil dicatat.");
    }

    public function storeReturn(Request $request): RedirectResponse
    {
        $branchId = $this->requireBranchId($request);
        $user = $request->user();

        $validated = $request->validate([
            'sales_invoice_id' => ['required', 'integer', 'exists:sales_invoices,id'],
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'settlement_type' => ['required', 'in:DEDUCT_AR,CASH_REFUND,ADD_DEPOSIT'],
            'financial_account_id' => ['nullable', 'integer', 'exists:financial_accounts,id'],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.sales_invoice_item_id' => ['required', 'integer', 'exists:sales_invoice_items,id'],
            'items.*.qty' => ['required', 'numeric', 'gt:0'],
            'items.*.condition' => ['required', 'in:GOOD,DAMAGED'],
        ]);

        $shiftId = CashierShift::forBranch($branchId)
            ->where('user_id', $user->id)
            ->where('status', 'OPEN')
            ->value('id');

        try {
            $salesReturn = $this->salesReturnService->processReturn([
                ...$validated,
                'branch_id' => $branchId,
                'cashier_shift_id' => $shiftId ? (int) $shiftId : null,
                'created_by' => (int) $user->id,
            ]);
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['return' => $e->getMessage()]);
        }

        return back()->with('success', "Retur penjualan {$salesReturn->return_number} berhasil diproses.");
    }

    protected function requireBranchId(Request $request): int
    {
        $branchId = BranchContext::resolveActiveBranchId($request);
        if (is_int($branchId)) {
            return $branchId;
        }

        $fallback = $request->user()->defaultBranchId();
        if ($fallback === null) {
            abort(403, 'Cabang aktif tidak ditemukan.');
        }

        $request->session()->put('active_branch_id', $fallback);

        return $fallback;
    }
}
