<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\Product;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class Phase3PosAndThermalReceiptTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_login_role_protection_and_strict_hpp_secrecy_in_pos_props(): void
    {
        $kasir = User::query()->where('username', 'kasir1')->firstOrFail();
        $gudang = User::query()->where('username', 'gudang1')->firstOrFail();
        $owner = User::query()->where('username', 'owner')->firstOrFail();
        $branch2 = Branch::query()->where('code', 'TOKO-02')->firstOrFail();

        // 1) Login via username + password
        $this->post('/login', [
            'username' => 'kasir1',
            'password' => 'password',
        ])->assertRedirect(route('home'));

        // 2) KASIR sees POS, but NEVER receives weighted_avg_cost or min_allowed_prices in Inertia props
        $this->actingAs($kasir)
            ->get('/pos')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Pos/Index')
                ->where('branch.code', 'TOKO-01')
                ->missing('products.0.weighted_avg_cost')
                ->missing('products.0.uoms.0.min_allowed_prices')
            );

        // 3) ADMIN_GUDANG is forbidden from accessing POS cashier terminal
        $this->actingAs($gudang)
            ->get('/pos')
            ->assertForbidden();

        // 4) OWNER receives weighted_avg_cost and can switch branch to TOKO-02 (58mm)
        $this->actingAs($owner)
            ->post('/branch/switch', ['branch_id' => $branch2->id])
            ->assertRedirect();

        $this->actingAs($owner)
            ->get('/pos')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Pos/Index')
                ->where('branch.code', 'TOKO-02')
                ->where('branch.thermal_paper_width', 58)
                ->has('products.0.weighted_avg_cost')
                ->has('products.0.uoms.0.min_allowed_prices')
            );
    }

    public function test_pos_http_hold_checkout_margin_guard_pin_flow_and_thermal_receipt_58mm_80mm(): void
    {
        $kasir = User::query()->where('username', 'kasir1')->firstOrFail();
        $branch1 = Branch::query()->where('code', 'TOKO-01')->firstOrFail();
        $etalase = Warehouse::withoutBranchScope()->where('code', 'T1-ETALASE')->firstOrFail();
        $drawer = FinancialAccount::withoutBranchScope()
            ->where('branch_id', $branch1->id)
            ->where('account_type', 'CASH_DRAWER')
            ->firstOrFail();
        $bank = FinancialAccount::withoutBranchScope()
            ->where('branch_id', $branch1->id)
            ->where('account_type', 'BANK')
            ->firstOrFail();

        $buyer = Customer::query()->where('code', 'CUST-001')->firstOrFail();
        $contractor = Customer::query()->where('code', 'KTR-001')->firstOrFail();
        $semen = Product::query()->where('short_code', 'SMN-TR50')->firstOrFail();
        $sakUom = $semen->uoms()->whereHas('unit', fn ($q) => $q->where('code', 'SAK'))->firstOrFail();

        // 1) Kasir must open shift first before checkout
        $this->actingAs($kasir)
            ->post('/pos/shifts/open', [
                'financial_account_id' => $drawer->id,
                'opening_cash' => 1500000,
            ])
            ->assertRedirect();

        // 2) Save Hold Cart then convert/checkout
        $this->actingAs($kasir)
            ->post('/pos/hold', [
                'customer_id' => $buyer->id,
                'contractor_id' => $contractor->id,
                'delivery_mode' => 'IMMEDIATE',
                'items' => [
                    [
                        'product_id' => $semen->id,
                        'product_uom_id' => $sakUom->id,
                        'qty' => 4,
                        'store_unit_price' => 66000,
                        'contractor_markup_unit' => 4000,
                    ],
                ],
            ])
            ->assertRedirect();

        $holdInvoice = SalesInvoice::withoutBranchScope()->where('status', 'HOLD')->firstOrFail();

        // 3) Trigger Margin Guard error when below margin without Owner PIN
        $this->actingAs($kasir)
            ->post('/pos/checkout', [
                'warehouse_id' => $etalase->id,
                'items' => [
                    [
                        'product_id' => $semen->id,
                        'product_uom_id' => $sakUom->id,
                        'qty' => 1,
                        'store_unit_price' => 58500, // Below 60.900 min margin
                    ],
                ],
                'payments' => [
                    ['payment_method' => 'CASH', 'financial_account_id' => $drawer->id, 'amount' => 58500],
                ],
            ])
            ->assertSessionHasErrors(['requires_owner_pin']);

        // 4) Checkout the HOLD cart with Contractor Up-Price (store 66.000 + markup 4.000 = printed 70.000 x 4 = 280.000)
        // Split payment: Rp 100.000 CASH + Rp 80.000 QRIS + Rp 100.000 Kasbon AR!
        $this->actingAs($kasir)
            ->post('/pos/checkout', [
                'hold_invoice_id' => $holdInvoice->id,
                'warehouse_id' => $etalase->id,
                'customer_id' => $buyer->id,
                'contractor_id' => $contractor->id,
                'delivery_mode' => 'IMMEDIATE',
                'items' => [
                    [
                        'product_id' => $semen->id,
                        'product_uom_id' => $sakUom->id,
                        'qty' => 4,
                        'store_unit_price' => 66000,
                        'contractor_markup_unit' => 4000,
                    ],
                ],
                'payments' => [
                    ['payment_method' => 'CASH', 'financial_account_id' => $drawer->id, 'amount' => 100000],
                    ['payment_method' => 'QRIS', 'financial_account_id' => $bank->id, 'amount' => 80000, 'reference_no' => 'QR-991'],
                ],
            ])
            ->assertRedirect()
            ->assertSessionHas('printed_invoice_id');

        $completed = $holdInvoice->fresh();
        $this->assertEquals('COMPLETED', $completed->status);
        $this->assertEquals('PARTIAL', $completed->payment_status);
        $this->assertEquals(280000.00, (float) $completed->grand_total);
        $this->assertEquals(0, (int) $completed->print_count);

        // 5) First Print via RawBT endpoint (58mm = 32 chars/line): print_count becomes 1, is_copy = false
        $firstPrintResp = $this->actingAs($kasir)
            ->postJson("/pos/invoices/{$completed->id}/receipt/rawbt?width=58")
            ->assertOk()
            ->json();

        $this->assertEquals(58, $firstPrintResp['paper_width']);
        $this->assertEquals(32, $firstPrintResp['char_width']);
        $this->assertEquals(1, $firstPrintResp['print_count']);
        $this->assertFalse($firstPrintResp['is_copy']);
        $this->assertStringNotContainsString('COPY / CETAK ULANG', $firstPrintResp['plain_text']);

        // Strictly prints printed_unit_price (70.000) & NEVER leaks store_unit_price (66.000)
        $this->assertStringContainsString('4 SAK x 70.000', $firstPrintResp['plain_text']);
        $this->assertStringNotContainsString('66.000', $firstPrintResp['plain_text']);

        // Prints daily_queue_no & Kasbon AR summary
        $this->assertStringContainsString('ANTREAN GUDANG: #001', $firstPrintResp['plain_text']);
        $this->assertStringContainsString('RINGKASAN KASBON PELANGGAN:', $firstPrintResp['plain_text']);
        $this->assertStringContainsString('100.000', $firstPrintResp['plain_text']);

        // Every line in 58mm plain_text respects 32 chars/line limit
        foreach (explode("\n", $firstPrintResp['plain_text']) as $line58) {
            $this->assertLessThanOrEqual(32, mb_strlen($line58), "Line exceeded 32 chars: [{$line58}]");
        }

        // Verify ESC/POS RawBT base64 deep-link payload
        $this->assertStringStartsWith('rawbt:base64,', $firstPrintResp['rawbt_url']);
        $decodedEscPos = base64_decode(substr($firstPrintResp['rawbt_url'], strlen('rawbt:base64,')), true);
        $this->assertNotFalse($decodedEscPos);
        $this->assertStringStartsWith("\x1B@", $decodedEscPos);

        // 6) Second Print via Browser Kiosk Print View (80mm = 48 chars/line): print_count becomes 2, prints COPY banner!
        $this->actingAs($kasir)
            ->get("/pos/invoices/{$completed->id}/print?width=80")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Pos/ReceiptPrint')
                ->where('receipt.paper_width', 80)
                ->where('receipt.char_width', 48)
                ->where('receipt.print_count', 2)
                ->where('receipt.is_copy', true)
            );

        $previewAfterSecondPrint = $this->actingAs($kasir)
            ->getJson("/pos/invoices/{$completed->id}/receipt?width=80")
            ->assertOk()
            ->json();

        $this->assertStringContainsString('*** COPY / CETAK ULANG ***', $previewAfterSecondPrint['plain_text']);
        foreach (explode("\n", $previewAfterSecondPrint['plain_text']) as $line80) {
            $this->assertLessThanOrEqual(48, mb_strlen($line80), "Line exceeded 48 chars: [{$line80}]");
        }
    }
}
