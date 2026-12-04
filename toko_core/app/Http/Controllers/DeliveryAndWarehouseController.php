<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\DeliveryOrder;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\ProductOffcut;
use App\Models\SalesInvoice;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\DeliveryOrderService;
use App\Services\StockTransferService;
use App\Support\BranchContext;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class DeliveryAndWarehouseController extends Controller
{
    public function __construct(
        protected DeliveryOrderService $deliveryOrderService,
        protected StockTransferService $stockTransferService,
    ) {}

    public function deliveries(Request $request): Response
    {
        $branchId = $this->requireBranchId($request);

        $pendingInvoices = SalesInvoice::forBranch($branchId)
            ->where('status', 'COMPLETED')
            ->whereIn('delivery_status', ['PENDING', 'PARTIAL'])
            ->with([
                'customer:id,code,name,phone,address',
                'items.product:id,short_code,name,base_unit_id',
                'items.product.baseUnit:id,code',
                'items.productUom.unit:id,code',
                'items.salesReturnItems',
            ])
            ->orderBy('invoice_date')
            ->get()
            ->map(function (SalesInvoice $inv) {
                return [
                    'id' => $inv->id,
                    'invoice_number' => $inv->invoice_number,
                    'daily_queue_no' => $inv->daily_queue_no,
                    'invoice_date' => $inv->invoice_date?->format('d/m/Y H:i'),
                    'delivery_status' => $inv->delivery_status,
                    'customer' => $inv->customer,
                    'items' => $inv->items->map(function ($it) {
                        $returnedBase = (float) $it->salesReturnItems->sum('base_qty');
                        $remainingBase = max(0.0, round((float) $it->base_qty - $returnedBase - (float) $it->delivered_base_qty, 4));
                        $rate = max(0.0001, (float) $it->conversion_rate);

                        return [
                            'id' => $it->id,
                            'product_id' => $it->product_id,
                            'product_name' => $it->product?->name,
                            'short_code' => $it->product?->short_code,
                            'unit_code' => $it->productUom?->unit?->code,
                            'base_unit_code' => $it->product?->baseUnit?->code,
                            'conversion_rate' => (float) $it->conversion_rate,
                            'ordered_qty' => (float) $it->qty,
                            'remaining_base_qty' => $remainingBase,
                            'remaining_uom_qty' => round($remainingBase / $rate, 4),
                        ];
                    })->filter(fn ($r) => $r['remaining_base_qty'] > 0.0001)->values()->all(),
                ];
            })
            ->values();

        $deliveryOrders = DeliveryOrder::forBranch($branchId)
            ->with([
                'salesInvoice:id,invoice_number,customer_id',
                'salesInvoice.customer:id,name',
                'warehouse:id,code,name',
                'driver:id,full_name',
                'items.product:id,short_code,name',
                'items.productUom.unit:id,code',
            ])
            ->orderByDesc('id')
            ->limit(40)
            ->get();

        $warehouses = Warehouse::forBranch($branchId)->where('is_active', true)->orderBy('id')->get();
        $drivers = User::query()
            ->where('role', UserRole::SUPIR)
            ->where('is_active', true)
            ->get(['id', 'full_name']);

        return Inertia::render('Deliveries/Index', [
            'pendingInvoices' => $pendingInvoices,
            'deliveryOrders' => $deliveryOrders,
            'warehouses' => $warehouses,
            'drivers' => $drivers,
        ]);
    }

    public function storeDelivery(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        if ($user->isSupir()) {
            abort(403, 'Supir hanya dapat mengonfirmasi pengantaran Surat Jalan.');
        }

        $branchId = $this->requireBranchId($request);

        $validated = $request->validate([
            'sales_invoice_id' => ['required', 'integer', 'exists:sales_invoices,id'],
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'driver_id' => ['nullable', 'integer', 'exists:users,id'],
            'vehicle_plate' => ['nullable', 'string', 'max:20'],
            'shipping_address' => ['nullable', 'string', 'max:1000'],
            'recipient_name' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.sales_invoice_item_id' => ['required', 'integer', 'exists:sales_invoice_items,id'],
            'items.*.qty' => ['required', 'numeric', 'gt:0'],
        ]);

        try {
            $do = $this->deliveryOrderService->createDeliveryOrder([
                ...$validated,
                'branch_id' => $branchId,
                'status' => 'SHIPPED',
                'created_by' => $user->id,
            ]);
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['delivery' => $e->getMessage()]);
        }

        return back()->with('success', "Surat Jalan {$do->do_number} berhasil diterbitkan.");
    }

    public function markDelivered(Request $request, int $deliveryOrderId): RedirectResponse
    {
        $validated = $request->validate([
            'recipient_name' => ['required', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $do = DeliveryOrder::query()->findOrFail($deliveryOrderId);

        try {
            $this->deliveryOrderService->markDelivered(
                deliveryOrderId: $do->id,
                recipientName: $validated['recipient_name'],
                notes: $validated['notes'] ?? null,
            );
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['delivery' => $e->getMessage()]);
        }

        return back()->with('success', "Surat Jalan {$do->do_number} dikonfirmasi terkirim (DELIVERED).");
    }

    public function printDeliveryOrder(int $deliveryOrderId): Response
    {
        $do = DeliveryOrder::query()
            ->with([
                'branch',
                'salesInvoice.customer',
                'warehouse',
                'driver',
                'creator',
                'items.product',
                'items.productUom.unit',
            ])
            ->findOrFail($deliveryOrderId);

        $do->increment('print_count');

        return Inertia::render('Deliveries/Print', [
            'deliveryOrder' => $do->fresh([
                'branch',
                'salesInvoice.customer',
                'warehouse',
                'driver',
                'creator',
                'items.product',
                'items.productUom.unit',
            ]),
        ]);
    }

    public function warehouseIndex(Request $request): Response
    {
        $branchId = $this->requireBranchId($request);
        $branchWarehouses = Warehouse::forBranch($branchId)->where('is_active', true)->orderBy('id')->get();
        $branchWarehouseIds = $branchWarehouses->pluck('id')->all();

        // All active warehouses across branches (for inter-branch transfer target!)
        $allWarehouses = Warehouse::withoutBranchScope()
            ->with('branch:id,code,name')
            ->where('is_active', true)
            ->orderBy('branch_id')
            ->orderBy('id')
            ->get();

        $stocks = InventoryStock::query()
            ->with(['product:id,short_code,name,base_unit_id,is_cuttable', 'product.baseUnit:id,code', 'warehouse:id,code,name,type'])
            ->whereIn('warehouse_id', $branchWarehouseIds)
            ->orderBy('product_id')
            ->get();

        $offcuts = ProductOffcut::query()
            ->with(['product:id,short_code,name,base_unit_id', 'product.baseUnit:id,code', 'warehouse:id,code,name'])
            ->whereIn('warehouse_id', $branchWarehouseIds)
            ->whereIn('status', ['AVAILABLE', 'RESERVED'])
            ->orderBy('status')
            ->orderBy('length_base')
            ->get();

        $productsForTransfer = Product::query()
            ->where('is_active', true)
            ->with(['baseUnit:id,code', 'uoms.unit:id,code'])
            ->orderBy('name')
            ->get(['id', 'short_code', 'name', 'base_unit_id']);

        $recentTransfers = StockTransfer::query()
            ->with(['fromWarehouse:id,code,name', 'toWarehouse:id,code,name', 'creator:id,full_name', 'items.product:id,short_code,name', 'items.productUom.unit:id,code'])
            ->where(fn ($q) => $q->whereIn('from_warehouse_id', $branchWarehouseIds)->orWhereIn('to_warehouse_id', $branchWarehouseIds))
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $recentMovements = StockMovement::query()
            ->with(['product:id,short_code,name', 'warehouse:id,code', 'creator:id,full_name'])
            ->whereIn('warehouse_id', $branchWarehouseIds)
            ->orderByDesc('id')
            ->limit(40)
            ->get();

        return Inertia::render('Warehouse/Index', [
            'branchWarehouses' => $branchWarehouses,
            'allWarehouses' => $allWarehouses,
            'stocks' => $stocks,
            'offcuts' => $offcuts,
            'productsForTransfer' => $productsForTransfer,
            'recentTransfers' => $recentTransfers,
            'recentMovements' => $recentMovements,
        ]);
    }

    public function storeTransfer(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'from_warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'to_warehouse_id' => ['required', 'integer', 'exists:warehouses,id', 'different:from_warehouse_id'],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.product_uom_id' => ['required', 'integer', 'exists:product_uoms,id'],
            'items.*.qty' => ['required', 'numeric', 'gt:0'],
        ]);

        try {
            $transfer = $this->stockTransferService->transfer(
                fromWarehouseId: (int) $validated['from_warehouse_id'],
                toWarehouseId: (int) $validated['to_warehouse_id'],
                items: $validated['items'],
                createdBy: (int) $request->user()->id,
                notes: $validated['notes'] ?? null,
            );
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['transfer' => $e->getMessage()]);
        }

        return back()->with('success', "Mutasi stok {$transfer->transfer_number} berhasil diselesaikan.");
    }

    public function scrapOffcut(int $offcutId): RedirectResponse
    {
        $offcut = ProductOffcut::query()->findOrFail($offcutId);
        if ($offcut->status !== 'AVAILABLE') {
            throw ValidationException::withMessages(['offcut' => 'Hanya sisa potongan berstatus AVAILABLE yang dapat di-scrap.']);
        }

        $offcut->update(['status' => 'SCRAPPED']);

        return back()->with('success', "Potongan #{$offcut->id} ditandai sebagai SCRAPPED.");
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
