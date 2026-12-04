<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CashierShiftController;
use App\Http\Controllers\DeliveryAndWarehouseController;
use App\Http\Controllers\OwnerDashboardController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\ReceivableAndReturnController;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductOffcut;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.attempt');
});

Route::middleware('auth')->group(function () {
    // Role-based primary workspace redirect
    Route::get('/', function (Request $request) {
        $user = $request->user();

        if ($user->isOwner()) {
            return redirect()->route('owner.dashboard');
        }
        if ($user->isKasir()) {
            return redirect()->route('pos.index');
        }
        if ($user->isAdminGudang()) {
            return redirect()->route('purchases.index');
        }

        return redirect()->route('deliveries.index');
    })->name('home');

    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::post('/branch/switch', [AuthController::class, 'switchBranch'])->name('branch.switch');

    Route::get('/status', function () {
        return Inertia::render('SystemStatus', [
            'branches' => Branch::query()->where('is_active', true)->orderBy('code')->get(),
            'stats' => [
                'branches' => Branch::query()->count(),
                'products' => Product::query()->count(),
                'offcuts' => ProductOffcut::query()->where('status', 'AVAILABLE')->count(),
                'customers' => Customer::query()->count(),
            ],
        ]);
    })->name('status');

    // 1. Owner Multi-Branch Profit & Cash Flow Dashboard (OWNER only)
    Route::middleware('role:OWNER')->prefix('owner')->name('owner.')->group(function () {
        Route::get('/dashboard', [OwnerDashboardController::class, 'index'])->name('dashboard');
        Route::post('/capital', [OwnerDashboardController::class, 'recordCapitalMutation'])->name('capital');
    });

    // 2. POS Cashier & Shift Management (OWNER & KASIR)
    Route::middleware('role:OWNER,KASIR')->group(function () {
        Route::prefix('pos')->name('pos.')->group(function () {
            Route::get('/', [PosController::class, 'index'])->name('index');
            Route::post('/hold', [PosController::class, 'hold'])->name('hold');
            Route::delete('/hold/{invoiceId}', [PosController::class, 'discardHold'])->name('hold.discard');
            Route::post('/checkout', [PosController::class, 'checkout'])->name('checkout');

            Route::get('/invoices/{invoiceId}/receipt', [PosController::class, 'receiptPreview'])->name('receipt.preview');
            Route::post('/invoices/{invoiceId}/receipt/rawbt', [PosController::class, 'receiptRawbt'])->name('receipt.rawbt');
            Route::get('/invoices/{invoiceId}/print', [PosController::class, 'printView'])->name('receipt.print');
            Route::post('/invoices/{invoiceId}/void', [PosController::class, 'void'])->name('void');

            Route::post('/shifts/open', [CashierShiftController::class, 'open'])->name('shifts.open');
            Route::post('/shifts/{shiftId}/close', [CashierShiftController::class, 'close'])->name('shifts.close');
            Route::post('/shifts/expense', [CashierShiftController::class, 'operationalExpense'])->name('shifts.expense');
        });

        Route::get('/shifts', [CashierShiftController::class, 'index'])->name('shifts.index');

        // 3. Kasbon AR, Project Returns, & Contractor Up-Price Payouts
        Route::prefix('receivables')->name('receivables.')->group(function () {
            Route::get('/', [ReceivableAndReturnController::class, 'index'])->name('index');
            Route::post('/pay', [ReceivableAndReturnController::class, 'payAr'])->name('pay');
            Route::post('/contractor-payout', [ReceivableAndReturnController::class, 'payoutContractor'])->name('contractor.payout');
            Route::post('/returns', [ReceivableAndReturnController::class, 'storeReturn'])->name('returns.store');
        });
    });

    // 4. Surat Jalan / Partial Delivery (All operational roles)
    Route::middleware('role:OWNER,KASIR,ADMIN_GUDANG,SUPIR')->prefix('deliveries')->name('deliveries.')->group(function () {
        Route::get('/', [DeliveryAndWarehouseController::class, 'deliveries'])->name('index');
        Route::post('/', [DeliveryAndWarehouseController::class, 'storeDelivery'])->name('store');
        Route::post('/{deliveryOrderId}/deliver', [DeliveryAndWarehouseController::class, 'markDelivered'])->name('deliver');
        Route::get('/{deliveryOrderId}/print', [DeliveryAndWarehouseController::class, 'printDeliveryOrder'])->name('print');
    });

    // 5. Warehouse Stock, Off-Cut Management, Transfers & Supplier Receiving (OWNER & ADMIN_GUDANG)
    Route::middleware('role:OWNER,ADMIN_GUDANG')->group(function () {
        Route::prefix('warehouse')->name('warehouse.')->group(function () {
            Route::get('/', [DeliveryAndWarehouseController::class, 'warehouseIndex'])->name('index');
            Route::post('/transfers', [DeliveryAndWarehouseController::class, 'storeTransfer'])->name('transfers.store');
            Route::post('/offcuts/{offcutId}/scrap', [DeliveryAndWarehouseController::class, 'scrapOffcut'])->name('offcuts.scrap');
        });

        Route::prefix('purchases')->name('purchases.')->group(function () {
            Route::get('/', [PurchaseController::class, 'index'])->name('index');
            Route::post('/orders', [PurchaseController::class, 'storeOrder'])->name('orders.store');
            Route::post('/receipts', [PurchaseController::class, 'storeReceipt'])->name('receipts.store');
            Route::post('/receipts/{receiptId}/finalize-price', [PurchaseController::class, 'finalizePrice'])->name('receipts.finalize');
            Route::post('/supplier-payments', [PurchaseController::class, 'paySupplier'])->name('supplier.pay');
        });
    });
});
