<?php

namespace App\Http\Controllers;

use App\Exceptions\CreditLimitExceededException;
use App\Exceptions\InvalidOwnerPinException;
use App\Exceptions\MarginGuardException;
use App\Models\CashierShift;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Services\PosCatalogService;
use App\Services\PosTransactionService;
use App\Services\ThermalReceiptService;
use App\Support\BranchContext;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PosController extends Controller
{
    public function __construct(
        protected PosTransactionService $posService,
        protected PosCatalogService $catalogService,
        protected ThermalReceiptService $receiptService,
    ) {}

    public function index(Request $request): Response
    {
        $branchId = $this->requireActiveBranch($request);

        return Inertia::render('Pos/Index', $this->catalogService->buildPosProps($branchId, $request->user()));
    }

    public function hold(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $branchId = $this->requireActiveBranch($request);
        $data = $this->validateCart($request);

        if (! empty($data['hold_invoice_id'])) {
            $this->findBranchHold((int) $data['hold_invoice_id']);
        }

        try {
            $invoice = $this->posService->saveHoldCart([
                ...$data,
                'branch_id' => $branchId,
                'created_by' => $user->id,
                'cashier_shift_id' => $this->resolveOpenShiftId($user, $branchId),
            ]);
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['pos' => $e->getMessage()]);
        }

        return back()->with('success', "Keranjang ditahan sebagai {$invoice->invoice_number}.");
    }

    public function discardHold(Request $request, int $invoiceId): RedirectResponse
    {
        $branchId = $this->requireActiveBranch($request);
        $this->findBranchHold($invoiceId);

        try {
            $this->posService->discardHoldCart($invoiceId, $branchId);
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['pos' => $e->getMessage()]);
        }

        return back()->with('success', 'Keranjang HOLD berhasil dihapus.');
    }

    public function checkout(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $branchId = $this->requireActiveBranch($request);
        $data = $this->validateCart($request, requirePayments: true);

        if (! empty($data['hold_invoice_id'])) {
            $this->findBranchHold((int) $data['hold_invoice_id']);
        }

        // Never trust the client's shift ID: resolve the user's own OPEN shift server-side.
        $shiftId = $this->resolveOpenShiftId($user, $branchId);
        if ($user->isKasir() && $shiftId === null) {
            throw ValidationException::withMessages([
                'pos' => 'Buka shift laci kasir terlebih dahulu sebelum memproses transaksi.',
            ]);
        }

        try {
            $invoice = $this->posService->checkout([
                ...$data,
                'branch_id' => $branchId,
                'created_by' => $user->id,
                'cashier_shift_id' => $shiftId,
            ]);
        } catch (MarginGuardException $e) {
            $this->throwOwnerPinRequired('MARGIN_GUARD', $e->getMessage());
        } catch (CreditLimitExceededException $e) {
            $this->throwOwnerPinRequired('CREDIT_LIMIT', $e->getMessage());
        } catch (InvalidOwnerPinException $e) {
            $this->throwOwnerPinRequired('INVALID_PIN', $e->getMessage());
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['pos' => $e->getMessage()]);
        }

        return back()
            ->with('success', "Transaksi {$invoice->invoice_number} berhasil disimpan.")
            ->with('printed_invoice_id', $invoice->id);
    }

    /**
     * Preview exactly what the NEXT print will look like (print_count + 1 simulated, not persisted).
     */
    public function receiptPreview(Request $request, int $invoiceId): JsonResponse
    {
        $invoice = $this->findBranchInvoice($invoiceId);
        $invoice->print_count = ((int) $invoice->print_count) + 1;

        return response()->json($this->receiptService->format($invoice, $this->paperWidthFrom($request)));
    }

    /**
     * Android RawBT print: increments print_count, then returns the ESC/POS rawbt:base64 deep-link.
     */
    public function receiptRawbt(Request $request, int $invoiceId): JsonResponse
    {
        $invoice = $this->findBranchInvoice($invoiceId);
        $printed = $this->posService->recordReceiptPrint($invoice->id);

        return response()->json($this->receiptService->format($printed, $this->paperWidthFrom($request)));
    }

    /**
     * Browser kiosk print page (@page 58mm/80mm). Increments print_count once per opened print job.
     */
    public function printView(Request $request, int $invoiceId): Response
    {
        $invoice = $this->findBranchInvoice($invoiceId);
        $printed = $this->posService->recordReceiptPrint($invoice->id);

        return Inertia::render('Pos/ReceiptPrint', [
            'receipt' => $this->receiptService->format($printed, $this->paperWidthFrom($request)),
        ]);
    }

    public function void(Request $request, int $invoiceId): RedirectResponse
    {
        $validated = $request->validate([
            'owner_pin' => ['nullable', 'string', 'max:20'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $invoice = $this->findBranchInvoice($invoiceId);

        try {
            $this->posService->voidInvoice(
                invoiceId: $invoice->id,
                actorUserId: (int) $request->user()->id,
                ownerPin: $validated['owner_pin'] ?? null,
                reason: $validated['reason'],
            );
        } catch (InvalidOwnerPinException $e) {
            throw ValidationException::withMessages([
                'void' => $e->getMessage(),
                'requires_owner_pin' => 'INVALID_PIN',
                'pin_message' => $e->getMessage(),
            ]);
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['void' => $e->getMessage()]);
        }

        return back()->with('success', "Nota {$invoice->invoice_number} berhasil dibatalkan (VOID).");
    }

    protected function validateCart(Request $request, bool $requirePayments = false): array
    {
        return $request->validate([
            'hold_invoice_id' => ['nullable', 'integer'],
            'warehouse_id' => ['nullable', 'integer'],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'contractor_id' => ['nullable', 'integer', 'exists:customers,id'],
            'delivery_mode' => ['nullable', 'in:IMMEDIATE,PENDING'],
            'due_date' => ['nullable', 'date'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'shipping_fee' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'owner_pin' => ['nullable', 'string', 'max:20'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.product_uom_id' => ['required', 'integer', 'exists:product_uoms,id'],
            'items.*.offcut_id' => ['nullable', 'integer'],
            'items.*.warehouse_id' => ['nullable', 'integer'],
            'items.*.qty' => ['required', 'numeric', 'gt:0'],
            'items.*.store_unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.contractor_markup_unit' => ['nullable', 'numeric', 'min:0'],
            'items.*.discount_amount' => ['nullable', 'numeric', 'min:0'],
            'payments' => [$requirePayments ? 'present' : 'nullable', 'array'],
            'payments.*.payment_method' => ['required', 'in:CASH,TRANSFER,QRIS,DEPOSIT_USE'],
            'payments.*.financial_account_id' => ['nullable', 'integer'],
            'payments.*.amount' => ['required', 'numeric', 'min:0'],
            'payments.*.reference_no' => ['nullable', 'string', 'max:100'],
        ]);
    }

    protected function requireActiveBranch(Request $request): int
    {
        $branchId = BranchContext::resolveActiveBranchId($request);
        if (is_int($branchId)) {
            return $branchId;
        }

        // POS always runs against one specific branch (Owner "ALL" mode falls back to default branch).
        $fallback = $request->user()->defaultBranchId();
        if ($fallback === null) {
            abort(403, 'Pengguna belum ditugaskan ke cabang mana pun.');
        }

        $request->session()->put('active_branch_id', $fallback);

        return $fallback;
    }

    protected function resolveOpenShiftId(User $user, int $branchId): ?int
    {
        $id = CashierShift::forBranch($branchId)
            ->where('user_id', $user->id)
            ->where('status', 'OPEN')
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * Branch-scoped lookup (BelongsToBranch): invoices of other branches resolve to 404.
     */
    protected function findBranchInvoice(int $invoiceId): SalesInvoice
    {
        return SalesInvoice::query()
            ->where('status', '!=', 'HOLD')
            ->findOrFail($invoiceId);
    }

    protected function findBranchHold(int $invoiceId): SalesInvoice
    {
        return SalesInvoice::query()
            ->where('status', 'HOLD')
            ->findOrFail($invoiceId);
    }

    protected function paperWidthFrom(Request $request): ?int
    {
        $width = (int) $request->input('width', 0);

        return in_array($width, [58, 80], true) ? $width : null;
    }

    protected function throwOwnerPinRequired(string $reason, string $message): never
    {
        throw ValidationException::withMessages([
            'requires_owner_pin' => $reason,
            'pin_message' => $message,
        ]);
    }
}
