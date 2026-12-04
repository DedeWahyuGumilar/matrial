<?php

namespace Database\Seeders;

use App\Enums\AccountType;
use App\Enums\CashCategory;
use App\Enums\UserRole;
use App\Enums\WarehouseType;
use App\Models\Branch;
use App\Models\CashTransaction;
use App\Models\FinancialAccount;
use App\Models\User;
use App\Models\UserBranch;
use App\Models\Warehouse;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class BranchAndUserSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Branches (80mm Pusat & 58mm Cabang)
        $pusat = Branch::query()->updateOrCreate(
            ['code' => 'TOKO-01'],
            [
                'name' => 'TB Sumber Jaya Pusat (Cikarang)',
                'receipt_header_name' => 'TB SUMBER JAYA - PUSAT',
                'receipt_address' => 'Jl. Raya Industri Cikarang No. 88, Bekasi',
                'receipt_phone' => '0812-8888-1001',
                'receipt_footer_text' => 'Barang yg sudah dipotong/dibeli tidak dapat ditukar kecuali cacat pabrik maks 2x24 jam.',
                'thermal_paper_width' => 80,
                'is_active' => true,
            ]
        );

        $cibitung = Branch::query()->updateOrCreate(
            ['code' => 'TOKO-02'],
            [
                'name' => 'TB Sumber Jaya Cabang Cibitung',
                'receipt_header_name' => 'TB SUMBER JAYA - CIBITUNG',
                'receipt_address' => 'Jl. Bosih Raya No. 45, Cibitung, Bekasi',
                'receipt_phone' => '0812-8888-2002',
                'receipt_footer_text' => 'Periksa barang sebelum truk berangkat. Komplain maks 1x24 jam.',
                'thermal_paper_width' => 58,
                'is_active' => true,
            ]
        );

        // 2. Users across all 4 roles
        $defaultPassword = Hash::make('password');

        $owner = User::query()->updateOrCreate(
            ['username' => 'owner'],
            [
                'full_name' => 'H. Hendra Wijaya',
                'password_hash' => $defaultPassword,
                'pin_code_hash' => Hash::make('123456'),
                'role' => UserRole::OWNER,
                'is_active' => true,
            ]
        );

        $kasir1 = User::query()->updateOrCreate(
            ['username' => 'kasir1'],
            [
                'full_name' => 'Siti Aminah (Kasir Pusat)',
                'password_hash' => $defaultPassword,
                'pin_code_hash' => null,
                'role' => UserRole::KASIR,
                'is_active' => true,
            ]
        );

        $kasir2 = User::query()->updateOrCreate(
            ['username' => 'kasir2'],
            [
                'full_name' => 'Dewi Sartika (Kasir Cibitung)',
                'password_hash' => $defaultPassword,
                'pin_code_hash' => null,
                'role' => UserRole::KASIR,
                'is_active' => true,
            ]
        );

        $gudang1 = User::query()->updateOrCreate(
            ['username' => 'gudang1'],
            [
                'full_name' => 'Agus Supriyanto (Gudang Pusat)',
                'password_hash' => $defaultPassword,
                'pin_code_hash' => null,
                'role' => UserRole::ADMIN_GUDANG,
                'is_active' => true,
            ]
        );

        $gudang2 = User::query()->updateOrCreate(
            ['username' => 'gudang2'],
            [
                'full_name' => 'Rudi Hartono (Gudang Cibitung)',
                'password_hash' => $defaultPassword,
                'pin_code_hash' => null,
                'role' => UserRole::ADMIN_GUDANG,
                'is_active' => true,
            ]
        );

        $supir1 = User::query()->updateOrCreate(
            ['username' => 'supir1'],
            [
                'full_name' => 'Pak Ujang (Engkel Pusat)',
                'password_hash' => $defaultPassword,
                'pin_code_hash' => null,
                'role' => UserRole::SUPIR,
                'is_active' => true,
            ]
        );

        $supir2 = User::query()->updateOrCreate(
            ['username' => 'supir2'],
            [
                'full_name' => 'Pak Dedi (Pick Up Cibitung)',
                'password_hash' => $defaultPassword,
                'pin_code_hash' => null,
                'role' => UserRole::SUPIR,
                'is_active' => true,
            ]
        );

        // 3. User-Branch Assignments
        $assignments = [
            [$owner->id, $pusat->id, true],
            [$owner->id, $cibitung->id, false],
            [$kasir1->id, $pusat->id, true],
            [$gudang1->id, $pusat->id, true],
            [$supir1->id, $pusat->id, true],
            [$kasir2->id, $cibitung->id, true],
            [$gudang2->id, $cibitung->id, true],
            [$supir2->id, $cibitung->id, true],
        ];

        foreach ($assignments as [$userId, $branchId, $isDefault]) {
            UserBranch::query()->updateOrCreate(
                ['user_id' => $userId, 'branch_id' => $branchId],
                ['is_default' => $isDefault]
            );
        }

        // 4. Warehouses per Branch (STOREFRONT & WAREHOUSE)
        $warehouses = [
            ['branch_id' => $pusat->id, 'code' => 'T1-ETALASE', 'name' => 'Etalase Depan Pusat', 'type' => WarehouseType::STOREFRONT],
            ['branch_id' => $pusat->id, 'code' => 'T1-GDG', 'name' => 'Gudang Belakang Pusat', 'type' => WarehouseType::WAREHOUSE],
            ['branch_id' => $cibitung->id, 'code' => 'T2-ETALASE', 'name' => 'Etalase Depan Cibitung', 'type' => WarehouseType::STOREFRONT],
            ['branch_id' => $cibitung->id, 'code' => 'T2-GDG', 'name' => 'Gudang Belakang Cibitung', 'type' => WarehouseType::WAREHOUSE],
        ];

        foreach ($warehouses as $wh) {
            Warehouse::withoutBranchScope()->updateOrCreate(
                ['code' => $wh['code']],
                [
                    'branch_id' => $wh['branch_id'],
                    'name' => $wh['name'],
                    'type' => $wh['type'],
                    'is_active' => true,
                ]
            );
        }

        // 5. Financial Accounts per Branch + Initial Owner Capital Ledger
        $accounts = [
            [
                'branch_id' => $pusat->id,
                'name' => 'Laci Kasir 1 - Pusat',
                'account_type' => AccountType::CASH_DRAWER,
                'account_number' => null,
                'opening_balance' => 1500000.00,
            ],
            [
                'branch_id' => $pusat->id,
                'name' => 'Brankas Utama - Pusat',
                'account_type' => AccountType::SAFE,
                'account_number' => null,
                'opening_balance' => 15000000.00,
            ],
            [
                'branch_id' => $pusat->id,
                'name' => 'BCA Bisnis - Pusat',
                'account_type' => AccountType::BANK,
                'account_number' => '7390-8812-01',
                'opening_balance' => 85000000.00,
            ],
            [
                'branch_id' => $cibitung->id,
                'name' => 'Laci Kasir 1 - Cibitung',
                'account_type' => AccountType::CASH_DRAWER,
                'account_number' => null,
                'opening_balance' => 1000000.00,
            ],
            [
                'branch_id' => $cibitung->id,
                'name' => 'Brankas Toko - Cibitung',
                'account_type' => AccountType::SAFE,
                'account_number' => null,
                'opening_balance' => 10000000.00,
            ],
            [
                'branch_id' => $cibitung->id,
                'name' => 'BCA Bisnis - Cibitung',
                'account_type' => AccountType::BANK,
                'account_number' => '7390-8812-02',
                'opening_balance' => 45000000.00,
            ],
        ];

        foreach ($accounts as $accData) {
            $account = FinancialAccount::withoutBranchScope()->firstOrCreate(
                [
                    'branch_id' => $accData['branch_id'],
                    'name' => $accData['name'],
                ],
                [
                    'account_type' => $accData['account_type'],
                    'account_number' => $accData['account_number'],
                    'current_balance' => $accData['opening_balance'],
                    'is_active' => true,
                ]
            );

            $hasInitialTx = CashTransaction::withoutBranchScope()
                ->where('financial_account_id', $account->id)
                ->where('category', CashCategory::OWNER_DRAW_INJECT->value)
                ->exists();

            if (! $hasInitialTx) {
                CashTransaction::withoutBranchScope()->create([
                    'branch_id' => $account->branch_id,
                    'financial_account_id' => $account->id,
                    'cashier_shift_id' => null,
                    'transaction_type' => 'IN',
                    'category' => CashCategory::OWNER_DRAW_INJECT,
                    'amount' => $accData['opening_balance'],
                    'balance_after' => $accData['opening_balance'],
                    'reference_type' => 'seed_initial_capital',
                    'reference_id' => $account->id,
                    'notes' => 'Modal awal pembukaan saldo akun cabang oleh Owner',
                    'created_by' => $owner->id,
                ]);
            }
        }
    }
}
