<?php

namespace App\Services;

use App\Models\SalesInvoice;

class ThermalReceiptService
{
    /**
     * Format a single width receipt (58mm = 32 chars/line, 80mm = 48 chars/line)
     * with both monospaced plain_text (for @page browser kiosk print) and ESC/POS RawBT deep-link.
     *
     * Enforces Rule #7:
     * - 58mm -> 32 chars/line, 80mm -> 48 chars/line
     * - Prints daily_queue_no, printed_unit_price (hiding contractor markup split!),
     *   previous/current AR balance summary for credit customers,
     *   and automatic "*** COPY / CETAK ULANG ***" header whenever print_count > 1.
     *
     * @return array{
     *   invoice_id: int,
     *   invoice_number: string,
     *   daily_queue_no: int,
     *   paper_width: int,
     *   char_width: int,
     *   print_count: int,
     *   is_copy: bool,
     *   plain_text: string,
     *   rawbt_url: string
     * }
     */
    public function format(SalesInvoice $invoice, ?int $overridePaperWidth = null): array
    {
        $invoice->loadMissing([
            'branch',
            'customer',
            'creator',
            'items.product',
            'items.productUom.unit',
            'payments',
        ]);

        $branch = $invoice->branch;
        $paperWidth = in_array($overridePaperWidth, [58, 80], true)
            ? $overridePaperWidth
            : ((int) ($branch?->thermal_paper_width ?? 58) === 80 ? 80 : 58);

        $cols = $paperWidth === 80 ? 48 : 32;
        $printCount = max(1, (int) $invoice->print_count);
        $isCopy = $printCount > 1;

        $sepDash = str_repeat('-', $cols);
        $sepEq = str_repeat('=', $cols);
        $lines = [];

        // 1. Automatic Reprint / Copy Banner whenever print_count > 1
        if ($isCopy) {
            $lines[] = $this->centerText('*** COPY / CETAK ULANG ***', $cols);
            $lines[] = $this->centerText("(Cetakan ke-{$printCount})", $cols);
            $lines[] = $sepDash;
        }

        // 2. Store Branch Header
        $headerName = strtoupper((string) ($branch?->receipt_header_name ?: 'TB SUMBER JAYA'));
        foreach ($this->wrapText($headerName, $cols) as $wLine) {
            $lines[] = $this->centerText($wLine, $cols);
        }

        if (! empty($branch?->receipt_address)) {
            foreach ($this->wrapText((string) $branch->receipt_address, $cols) as $addrLine) {
                $lines[] = $this->centerText($addrLine, $cols);
            }
        }

        if (! empty($branch?->receipt_phone)) {
            $lines[] = $this->centerText('Telp/WA: '.$branch->receipt_phone, $cols);
        }

        $lines[] = $sepEq;

        // 3. Daily Queue Number & Invoice Metadata
        $queueStr = sprintf('ANTREAN GUDANG: #%03d', (int) $invoice->daily_queue_no);
        $lines[] = $this->centerText($queueStr, $cols);
        $lines[] = $sepDash;

        $lines[] = $this->leftRight('No Nota', (string) $invoice->invoice_number, $cols);
        $lines[] = $this->leftRight('Tanggal', $invoice->invoice_date?->format('d/m/Y H:i') ?? now()->format('d/m/Y H:i'), $cols);
        $lines[] = $this->leftRight('Kasir', $this->truncate((string) ($invoice->creator?->full_name ?: '-'), $cols - 8), $cols);
        $lines[] = $this->leftRight('Plg', $this->truncate((string) ($invoice->customer?->name ?: 'Umum'), $cols - 6), $cols);

        $deliveryLabel = $invoice->delivery_status === 'COMPLETED' ? 'AMBIL LANGSUNG' : 'BARANG TITIP';
        $lines[] = $this->leftRight('Kirim', $deliveryLabel, $cols);
        $lines[] = $sepDash;

        // 4. Line Items (Strictly prints printed_unit_price & subtotal — never leaks store_unit_price!)
        foreach ($invoice->items as $item) {
            $prodName = (string) ($item->product?->name ?: 'Item');
            foreach ($this->wrapText($prodName, $cols) as $pLine) {
                $lines[] = $pLine;
            }

            $qtyFormatted = $this->formatQty((float) $item->qty);
            $unitCode = (string) ($item->productUom?->unit?->code ?: 'PCS');
            $printedUnit = $this->formatMoney((float) $item->printed_unit_price);
            $lineSubtotal = $this->formatMoney((float) $item->subtotal);

            $leftSpec = "{$qtyFormatted} {$unitCode} x {$printedUnit}";
            $lines[] = $this->leftRight($leftSpec, $lineSubtotal, $cols);

            if ((float) $item->discount_amount > 0) {
                $lines[] = $this->leftRight('  Diskon Item', '-'.$this->formatMoney((float) $item->discount_amount), $cols);
            }
        }

        $lines[] = $sepDash;

        // 5. Totals & Payment Breakdown
        $itemsPrintedSum = (float) $invoice->items->sum('subtotal');
        if ((float) $invoice->discount_amount > 0 || (float) $invoice->shipping_fee > 0) {
            $lines[] = $this->leftRight('Subtotal', 'Rp'.$this->formatMoney($itemsPrintedSum), $cols);
        }

        if ((float) $invoice->discount_amount > 0) {
            $lines[] = $this->leftRight('Diskon Nota', '-Rp'.$this->formatMoney((float) $invoice->discount_amount), $cols);
        }

        if ((float) $invoice->shipping_fee > 0) {
            $lines[] = $this->leftRight('Ongkos Kirim', 'Rp'.$this->formatMoney((float) $invoice->shipping_fee), $cols);
        }

        $lines[] = $this->leftRight('TOTAL NOTA', 'Rp'.$this->formatMoney((float) $invoice->grand_total), $cols);
        $lines[] = $sepDash;

        foreach ($invoice->payments as $pay) {
            $label = match ($pay->payment_method) {
                'CASH' => 'Bayar Tunai',
                'TRANSFER' => 'Bayar Transfer',
                'QRIS' => 'Bayar QRIS',
                'DEPOSIT_USE' => 'Potong Deposit',
                default => 'Bayar '.$pay->payment_method,
            };
            $lines[] = $this->leftRight($label, 'Rp'.$this->formatMoney((float) $pay->amount), $cols);
        }

        $unpaidInvoiceAr = max(0.0, round((float) $invoice->grand_total - (float) $invoice->paid_amount, 2));
        $lines[] = $this->leftRight(
            'Status Bayar',
            $invoice->payment_status === 'PAID' ? 'LUNAS' : 'KASBON ('.$invoice->payment_status.')',
            $cols
        );

        // 6. Credit / Kasbon AR Summary for Registered Credit Customers
        $prevAr = round((float) $invoice->previous_ar_balance, 2);
        $projectedAr = round($prevAr + $unpaidInvoiceAr, 2);

        if ($invoice->customer_id !== null && ($prevAr > 0 || $unpaidInvoiceAr > 0)) {
            $lines[] = $sepDash;
            $lines[] = 'RINGKASAN KASBON PELANGGAN:';
            $lines[] = $this->leftRight('Kasbon Lama', 'Rp'.$this->formatMoney($prevAr), $cols);
            $lines[] = $this->leftRight('Kasbon Nota Ini', 'Rp'.$this->formatMoney($unpaidInvoiceAr), $cols);
            $lines[] = $this->leftRight('Total Kasbon', 'Rp'.$this->formatMoney($projectedAr), $cols);
            if ($invoice->due_date) {
                $lines[] = $this->leftRight('Jatuh Tempo', $invoice->due_date->format('d/m/Y'), $cols);
            }
        }

        // 7. Footer Text
        $lines[] = $sepEq;
        if (! empty($branch?->receipt_footer_text)) {
            foreach ($this->wrapText((string) $branch->receipt_footer_text, $cols) as $fLine) {
                $lines[] = $this->centerText($fLine, $cols);
            }
        }
        $lines[] = $this->centerText('-- Terima Kasih --', $cols);

        $plainText = implode("\n", $lines);
        $escPosBytes = $this->encodeEscPos($plainText, $isCopy, $headerName);

        return [
            'invoice_id' => (int) $invoice->id,
            'invoice_number' => (string) $invoice->invoice_number,
            'daily_queue_no' => (int) $invoice->daily_queue_no,
            'paper_width' => $paperWidth,
            'char_width' => $cols,
            'print_count' => $printCount,
            'is_copy' => $isCopy,
            'plain_text' => $plainText,
            'rawbt_url' => 'rawbt:base64,'.base64_encode($escPosBytes),
        ];
    }

    /**
     * Build a complete dual-width payload (both 58mm and 80mm) for instant POS modal switching.
     */
    public function buildBundle(SalesInvoice $invoice): array
    {
        $invoice->loadMissing('branch');
        $defaultWidth = ((int) ($invoice->branch?->thermal_paper_width ?? 58) === 80) ? 80 : 58;

        return [
            'invoice_id' => (int) $invoice->id,
            'invoice_number' => (string) $invoice->invoice_number,
            'daily_queue_no' => (int) $invoice->daily_queue_no,
            'print_count' => max(1, (int) $invoice->print_count),
            'active_width' => $defaultWidth,
            'receipt_58' => $this->format($invoice, 58),
            'receipt_80' => $this->format($invoice, 80),
        ];
    }

    /**
     * Encode receipt lines into standard ESC/POS binary command stream for Android RawBT.
     */
    protected function encodeEscPos(string $plainText, bool $isCopy, string $headerName): string
    {
        $esc = "\x1B";
        $gs = "\x1D";

        $buf = $esc.'@';           // Initialize printer
        $buf .= $esc.'a'."\x00";   // Left alignment (since lines are pre-centered/padded to exact column width)

        $lines = explode("\n", $plainText);
        foreach ($lines as $line) {
            $trimmed = trim($line);
            $shouldBold = ($isCopy && str_contains($trimmed, 'COPY / CETAK ULANG'))
                || $trimmed === $headerName
                || str_starts_with($trimmed, 'ANTREAN GUDANG:')
                || str_starts_with($trimmed, 'TOTAL NOTA');

            if ($shouldBold) {
                $buf .= $esc.'E'."\x01".$line."\n".$esc.'E'."\x00";
            } else {
                $buf .= $line."\n";
            }
        }

        $buf .= "\n\n\n";
        $buf .= $gs.'V'."\x41"."\x10"; // Feed & partial cut

        return $buf;
    }

    protected function leftRight(string $left, string $right, int $cols): string
    {
        $leftLen = mb_strlen($left);
        $rightLen = mb_strlen($right);

        if ($leftLen + 1 + $rightLen <= $cols) {
            $spaces = $cols - $leftLen - $rightLen;

            return $left.str_repeat(' ', $spaces).$right;
        }

        // If combined exceeds line width, place right value right-aligned on next line
        $trimmedLeft = mb_substr($left, 0, $cols);
        $padRight = max(0, $cols - $rightLen);

        return $trimmedLeft."\n".str_repeat(' ', $padRight).$right;
    }

    protected function centerText(string $text, int $cols): string
    {
        $text = trim($text);
        $len = mb_strlen($text);
        if ($len >= $cols) {
            return mb_substr($text, 0, $cols);
        }

        $leftPad = (int) floor(($cols - $len) / 2);

        return str_repeat(' ', $leftPad).$text;
    }

    /**
     * @return array<int, string>
     */
    protected function wrapText(string $text, int $cols): array
    {
        $clean = preg_replace('/\s+/', ' ', trim($text)) ?: '';
        if ($clean === '') {
            return [];
        }

        return explode("\n", wordwrap($clean, $cols, "\n", true));
    }

    protected function truncate(string $text, int $maxLen): string
    {
        $maxLen = max(4, $maxLen);

        // ASCII-only ellipsis: thermal printers in ESC/POS mode cannot render UTF-8 "…"
        return mb_strlen($text) > $maxLen ? mb_substr($text, 0, $maxLen - 2).'..' : $text;
    }

    protected function formatMoney(float $amount): string
    {
        return number_format(round($amount), 0, ',', '.');
    }

    protected function formatQty(float $qty): string
    {
        return rtrim(rtrim(number_format($qty, 4, ',', '.'), '0'), ',');
    }
}
