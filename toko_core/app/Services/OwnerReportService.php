<?php

namespace App\Services;

use App\Enums\CashCategory;
use App\Models\Branch;
use App\Models\CashTransaction;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\InventoryStock;
use App\Models\PurchaseReceipt;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceItem;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use Carbon\Carbon;

class OwnerReportService
{
    /**
     * Build single-branch or consolidated multi-branch profit, inventory, AR/AP, and cash-flow analytics.
     * Strictly separates Store Revenue (`store_subtotal`) from Contractor Up-Price (`contractor_markup_total`).
     */
    public function buildDashboard(?int $branchId, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $start = $dateFrom
            ? Carbon::parse($dateFrom)->startOfDay()
            : now()->startOfMonth()->startOfDay();
        $end = $dateTo
            ? Carbon::parse($dateTo)->endOfDay()
            : now()->endOfDay();

        $branches = Branch::query()
            ->where('is_active', true)
            ->when($branchId !== null, fn ($q) => $q->whereKey($branchId))
            ->orderBy('code')
            ->get();

        $branchIds = $branches->pluck('id')->map(fn ($id) => (int) $id)->all();

        $perBranchMetrics = [];
        $totals = [
            'invoice_count' => 0,
            'gross_printed_sales' => 0.0,
            'store_net_revenue' => 0.0,
            'contractor_markup_billed' => 0.0,
            'cogs_hpp' => 0.0,
            'gross_profit' => 0.0,
            'operational_and_unloading_expenses' => 0.0,
            'net_profit' => 0.0,
            'cash_and_bank_balance' => 0.0,
            'inventory_valuation' => 0.0,
            'unpaid_supplier_ap' => 0.0,
        ];

        foreach ($branches as $branch) {
            $bId = (int) $branch->id;

            // 1. Completed Invoices in period
            $invoicesQuery = SalesInvoice::withoutBranchScope()
                ->where('branch_id', $bId)
                ->where('status', 'COMPLETED')
                ->whereBetween('invoice_date', [$start, $end]);

            $invoiceIds = (clone $invoicesQuery)->pluck('id');
            $invoiceCount = $invoiceIds->count();

            $storeSubtotalSum = (float) (clone $invoicesQuery)->sum('store_subtotal');
            $discountSum = (float) (clone $invoicesQuery)->sum('discount_amount');
            $shippingSum = (float) (clone $invoicesQuery)->sum('shipping_fee');
            $markupBilledSum = (float) (clone $invoicesQuery)->sum('contractor_markup_total');
            $printedGrandSum = (float) (clone $invoicesQuery)->sum('grand_total');

            // Deduct store refunds on returns in period
            $returnsQuery = SalesReturn::withoutBranchScope()
                ->where('branch_id', $bId)
                ->whereBetween('return_date', [$start, $end]);
            $returnIds = (clone $returnsQuery)->pluck('id');
            $storeRefundSum = (float) (clone $returnsQuery)->sum('store_refund_amount');

            $storeNetRevenue = round(($storeSubtotalSum - $discountSum + $shippingSum) - $storeRefundSum, 2);

            // 2. COGS (HPP Snapshot) minus proportional HPP of GOOD returned items
            $grossCogs = $invoiceIds->isNotEmpty()
                ? (float) SalesInvoiceItem::query()->whereIn('sales_invoice_id', $invoiceIds)->sum('cost_snapshot')
                : 0.0;

            $returnedGoodCogs = 0.0;
            if ($returnIds->isNotEmpty()) {
                $goodReturnItems = SalesReturnItem::query()
                    ->with('salesInvoiceItem')
                    ->whereIn('sales_return_id', $returnIds)
                    ->where('condition', 'GOOD')
                    ->get();

                foreach ($goodReturnItems as $rItem) {
                    $origItem = $rItem->salesInvoiceItem;
                    if ($origItem && (float) $origItem->base_qty > 0) {
                        $returnedGoodCogs += ((float) $origItem->cost_snapshot * (float) $rItem->base_qty) / (float) $origItem->base_qty;
                    }
                }
            }

            $netCogs = max(0.0, round($grossCogs - $returnedGoodCogs, 2));
            $grossProfit = round($storeNetRevenue - $netCogs, 2);

            // 3. Branch Expenses (OPERATIONAL_EXPENSE + UNLOADING_EXPENSE)
            $expenses = (float) CashTransaction::withoutBranchScope()
                ->where('branch_id', $bId)
                ->where('transaction_type', 'OUT')
                ->whereIn('category', [
                    CashCategory::OPERATIONAL_EXPENSE->value,
                    CashCategory::UNLOADING_EXPENSE->value,
                ])
                ->whereBetween('created_at', [$start, $end])
                ->sum('amount');

            $netProfit = round($grossProfit - $expenses, 2);

            // 4. Live Cash/Safe/Bank Balance, Inventory Valuation, & Supplier AP for Branch
            $cashAndBank = (float) FinancialAccount::withoutBranchScope()
                ->where('branch_id', $bId)
                ->where('is_active', true)
                ->sum('current_balance');

            $inventoryVal = (float) InventoryStock::query()
                ->join('warehouses', 'warehouses.id', '=', 'inventory_stocks.warehouse_id')
                ->join('products', 'products.id', '=', 'inventory_stocks.product_id')
                ->where('warehouses.branch_id', $bId)
                ->selectRaw('COALESCE(SUM(inventory_stocks.base_qty * products.weighted_avg_cost), 0) as total_val')
                ->value('total_val');

            $supplierAp = (float) PurchaseReceipt::withoutBranchScope()
                ->where('branch_id', $bId)
                ->where('pricing_status', 'PRICED')
                ->whereIn('payment_status', ['UNPAID', 'PARTIAL'])
                ->selectRaw('COALESCE(SUM(total_amount - paid_amount), 0) as unpaid_ap')
                ->value('unpaid_ap');

            $row = [
                'branch_id' => $bId,
                'branch_code' => $branch->code,
                'branch_name' => $branch->name,
                'invoice_count' => $invoiceCount,
                'gross_printed_sales' => round($printedGrandSum, 2),
                'store_net_revenue' => $storeNetRevenue,
                'contractor_markup_billed' => round($markupBilledSum, 2),
                'cogs_hpp' => $netCogs,
                'gross_profit' => $grossProfit,
                'expenses' => round($expenses, 2),
                'net_profit' => $netProfit,
                'cash_and_bank_balance' => round($cashAndBank, 2),
                'inventory_valuation' => round($inventoryVal, 2),
                'unpaid_supplier_ap' => round($supplierAp, 2),
            ];

            $perBranchMetrics[] = $row;

            $totals['invoice_count'] += $row['invoice_count'];
            $totals['gross_printed_sales'] = round($totals['gross_printed_sales'] + $row['gross_printed_sales'], 2);
            $totals['store_net_revenue'] = round($totals['store_net_revenue'] + $row['store_net_revenue'], 2);
            $totals['contractor_markup_billed'] = round($totals['contractor_markup_billed'] + $row['contractor_markup_billed'], 2);
            $totals['cogs_hpp'] = round($totals['cogs_hpp'] + $row['cogs_hpp'], 2);
            $totals['gross_profit'] = round($totals['gross_profit'] + $row['gross_profit'], 2);
            $totals['operational_and_unloading_expenses'] = round($totals['operational_and_unloading_expenses'] + $row['expenses'], 2);
            $totals['net_profit'] = round($totals['net_profit'] + $row['net_profit'], 2);
            $totals['cash_and_bank_balance'] = round($totals['cash_and_bank_balance'] + $row['cash_and_bank_balance'], 2);
            $totals['inventory_valuation'] = round($totals['inventory_valuation'] + $row['inventory_valuation'], 2);
            $totals['unpaid_supplier_ap'] = round($totals['unpaid_supplier_ap'] + $row['unpaid_supplier_ap'], 2);
        }

        // Global Customer Receivables & Contractor Payables
        $globalActiveAr = round((float) Customer::query()->sum('current_ar_balance'), 2);
        $globalContractorMarkupPayable = round((float) Customer::query()->sum('markup_payable_balance'), 2);
        $globalCustomerDeposit = round((float) Customer::query()->sum('deposit_balance'), 2);

        $accounts = FinancialAccount::withoutBranchScope()
            ->with('branch:id,code,name')
            ->whereIn('branch_id', $branchIds)
            ->where('is_active', true)
            ->orderBy('branch_id')
            ->orderBy('id')
            ->get(['id', 'branch_id', 'name', 'account_type', 'account_number', 'current_balance']);

        $recentCashLedger = CashTransaction::withoutBranchScope()
            ->with(['branch:id,code', 'financialAccount:id,name,account_type', 'creator:id,full_name'])
            ->whereIn('branch_id', $branchIds)
            ->whereBetween('created_at', [$start, $end])
            ->orderByDesc('id')
            ->limit(60)
            ->get();

        $lowStockAlerts = InventoryStock::query()
            ->with(['product:id,short_code,name,base_unit_id', 'product.baseUnit:id,code', 'warehouse:id,branch_id,code,name'])
            ->whereHas('warehouse', fn ($q) => $q->whereIn('branch_id', $branchIds))
            ->whereColumn('available_base_qty', '<=', 'min_warehouse_qty_base')
            ->orderBy('available_base_qty')
            ->limit(25)
            ->get();

        return [
            'filters' => [
                'branch_id' => $branchId ?? 'ALL',
                'date_from' => $start->toDateString(),
                'date_to' => $end->toDateString(),
            ],
            'totals' => [
                ...$totals,
                'global_active_ar' => $globalActiveAr,
                'global_contractor_payable' => $globalContractorMarkupPayable,
                'global_customer_deposit' => $globalCustomerDeposit,
            ],
            'perBranchMetrics' => $perBranchMetrics,
            'accounts' => $accounts,
            'recentCashLedger' => $recentCashLedger,
            'lowStockAlerts' => $lowStockAlerts,
        ];
    }
}
