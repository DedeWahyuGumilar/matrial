<?php

namespace App\Http\Controllers;

use App\Models\FinancialAccount;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReceipt;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\PurchaseReceiptService;
use App\Support\BranchContext;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PurchaseController extends Controller
{
    public function __construct(
        protected PurchaseReceiptService $purchaseService,
    ) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $isOwner = $user->isOwner();
        $branchId = $this->requireBranchId($request);

        $suppliers = Supplier::query()->where('is_active', true)->orderBy('name')->get();
        $warehouses = Warehouse::forBranch($branchId)->where('is_active', true)->orderBy('id')->get();
        $financialAccounts = FinancialAccount::forBranch($branchId)
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'name', 'account_type']);

        $products = Product::query()
            ->where('is_active', true)
            ->with(['baseUnit:id,code', 'uoms.unit:id,code'])
            ->orderBy('name')
            ->get()
            ->map(function (Product $p) use ($isOwner) {
                $row = [
                    'id' => $p->id,
                    'short_code' => $p->short_code,
                    'name' => $p->name,
                    'base_unit_code' => $p->baseUnit?->code,
                    'uoms' => $p->uoms->map(fn ($u) => [
                        'id' => $u->id,
                        'unit_code' => $u->unit?->code,
                        'conversion_rate' => (float) $u->conversion_rate,
                        'is_default_purchase' => (bool) $u->is_default_purchase,
                    ])->values()->all(),
                ];

                if ($isOwner) {
                    $row['weighted_avg_cost'] = (float) $p->weighted_avg_cost;
                }

                return $row;
            });

        $purchaseOrders = PurchaseOrder::forBranch($branchId)
            ->with(['supplier:id,name', 'items.product:id,short_code,name', 'items.productUom.unit:id,code'])
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $receipts = PurchaseReceipt::forBranch($branchId)
            ->with(['supplier:id,name', 'warehouse:id,code,name', 'items.product:id,short_code,name', 'items.productUom.unit:id,code'])
            ->orderByDesc('id')
            ->limit(40)
            ->get();

        $supplierPayments = SupplierPayment::forBranch($branchId)
            ->with(['supplier:id,name', 'financialAccount:id,name', 'allocations.purchaseReceipt:id,receipt_number'])
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        return Inertia::render('Purchases/Index', [
            'suppliers' => $suppliers,
            'warehouses' => $warehouses,
            'financialAccounts' => $financialAccounts,
            'products' => $products,
            'purchaseOrders' => $purchaseOrders,
            'receipts' => $receipts,
            'supplierPayments' => $supplierPayments,
        ]);
    }

    public function storeOrder(Request $request): RedirectResponse
    {
        $branchId = $this->requireBranchId($request);

        $validated = $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'order_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.product_uom_id' => ['required', 'integer', 'exists:product_uoms,id'],
            'items.*.ordered_qty' => ['required', 'numeric', 'gt:0'],
            'items.*.estimated_unit_cost' => ['nullable', 'numeric', 'min:0'],
        ]);

        try {
            $po = $this->purchaseService->createPurchaseOrder([
                ...$validated,
                'branch_id' => $branchId,
                'status' => 'SENT',
                'created_by' => (int) $request->user()->id,
            ]);
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['purchase' => $e->getMessage()]);
        }

        return back()->with('success', "Purchase Order {$po->po_number} berhasil dibuat.");
    }

    public function storeReceipt(Request $request): RedirectResponse
    {
        $branchId = $this->requireBranchId($request);

        $validated = $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'purchase_order_id' => ['nullable', 'integer', 'exists:purchase_orders,id'],
            'supplier_invoice_number' => ['nullable', 'string', 'max:50'],
            'due_date' => ['nullable', 'date'],
            'pricing_status' => ['required', 'in:PRICED,UNPRICED'],
            'unloading_cost' => ['nullable', 'numeric', 'min:0'],
            'unloading_account_id' => ['nullable', 'integer', 'exists:financial_accounts,id'],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.product_uom_id' => ['required', 'integer', 'exists:product_uoms,id'],
            'items.*.paid_qty' => ['required', 'numeric', 'min:0'],
            'items.*.bonus_qty' => ['nullable', 'numeric', 'min:0'],
            'items.*.rejected_qty' => ['nullable', 'numeric', 'min:0'],
            'items.*.unit_cost' => ['nullable', 'numeric', 'min:0'],
        ]);

        try {
            $receipt = $this->purchaseService->receiveGoods([
                ...$validated,
                'branch_id' => $branchId,
                'created_by' => (int) $request->user()->id,
            ]);
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['purchase' => $e->getMessage()]);
        }

        return back()->with('success', "Penerimaan barang {$receipt->receipt_number} berhasil dicatat.");
    }

    public function finalizePrice(Request $request, int $receiptId): RedirectResponse
    {
        $receipt = PurchaseReceipt::query()->findOrFail($receiptId);

        $validated = $request->validate([
            'supplier_invoice_number' => ['nullable', 'string', 'max:50'],
            'due_date' => ['nullable', 'date'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.purchase_receipt_item_id' => ['required', 'integer', 'exists:purchase_receipt_items,id'],
            'items.*.unit_cost' => ['required', 'numeric', 'gt:0'],
        ]);

        try {
            $this->purchaseService->finalizeUnpricedReceipt(
                purchaseReceiptId: $receipt->id,
                itemPrices: $validated['items'],
                supplierInvoiceNumber: $validated['supplier_invoice_number'] ?? null,
                dueDate: $validated['due_date'] ?? null,
            );
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['purchase' => $e->getMessage()]);
        }

        return back()->with('success', "Faktur harga {$receipt->receipt_number} berhasil difinalisasi & HPP diperbarui.");
    }

    public function paySupplier(Request $request): RedirectResponse
    {
        if (! $request->user()->isOwner()) {
            abort(403, 'Hanya OWNER yang dapat mengotorisasi pembayaran utang supplier.');
        }

        $branchId = $this->requireBranchId($request);

        $validated = $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'financial_account_id' => ['required', 'integer', 'exists:financial_accounts,id'],
            'payment_method' => ['required', 'in:CASH,TRANSFER,GIRO'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'reference_no' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
            'allocations' => ['required', 'array', 'min:1'],
            'allocations.*.purchase_receipt_id' => ['required', 'integer', 'exists:purchase_receipts,id'],
            'allocations.*.allocated_amount' => ['required', 'numeric', 'gt:0'],
        ]);

        try {
            $payment = $this->purchaseService->paySupplier([
                ...$validated,
                'branch_id' => $branchId,
                'created_by' => (int) $request->user()->id,
            ]);
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['purchase' => $e->getMessage()]);
        }

        return back()->with('success', "Pembayaran supplier {$payment->payment_number} berhasil dicatat.");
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
