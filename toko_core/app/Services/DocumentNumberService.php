<?php

namespace App\Services;

use App\Models\Branch;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class DocumentNumberService
{
    /**
     * Generate a unique sequential document number safely within a DB transaction.
     * Example: INV-TOKO01-20261203-0001
     */
    public function generate(
        string $prefix,
        string $table,
        string $column,
        ?int $branchId = null,
        ?CarbonInterface $date = null,
    ): string {
        $dateObj = $date ?: now();
        $datePart = $dateObj->format('Ymd');

        $branchPart = 'GLOBAL';
        if ($branchId !== null) {
            $branchCode = Branch::query()->whereKey($branchId)->value('code') ?? ('B'.$branchId);
            $branchPart = preg_replace('/[^A-Z0-9]/', '', strtoupper($branchCode)) ?: ('B'.$branchId);
        }

        $basePattern = $branchId !== null
            ? "{$prefix}-{$branchPart}-{$datePart}-"
            : "{$prefix}-{$datePart}-";

        $latest = DB::table($table)
            ->where($column, 'like', $basePattern.'%')
            ->lockForUpdate()
            ->orderByDesc($column)
            ->value($column);

        $nextSeq = 1;
        if (is_string($latest) && str_starts_with($latest, $basePattern)) {
            $tail = substr($latest, strlen($basePattern));
            if (is_numeric($tail)) {
                $nextSeq = ((int) $tail) + 1;
            }
        }

        return $basePattern.str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Generate next daily queue number (#001, #002...) per branch per date for sales_invoices.
     */
    public function nextDailyQueueNo(int $branchId, ?CarbonInterface $date = null): int
    {
        $dateStr = ($date ?: now())->toDateString();

        $maxQueue = DB::table('sales_invoices')
            ->where('branch_id', $branchId)
            ->whereDate('invoice_date', $dateStr)
            ->lockForUpdate()
            ->max('daily_queue_no');

        return ((int) $maxQueue) + 1;
    }
}
