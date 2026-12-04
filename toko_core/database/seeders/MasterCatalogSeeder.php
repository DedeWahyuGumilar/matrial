<?php

namespace Database\Seeders;

use App\Enums\CustomerTier;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Supplier;
use App\Models\Unit;
use Illuminate\Database\Seeder;

class MasterCatalogSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Units (Satuan)
        $units = [
            ['code' => 'SAK', 'name' => 'Sak'],
            ['code' => 'KG', 'name' => 'Kilogram'],
            ['code' => 'GRAM', 'name' => 'Gram'],
            ['code' => 'BIJI', 'name' => 'Biji / Buah'],
            ['code' => 'PCS', 'name' => 'Pcs'],
            ['code' => 'KUBIK', 'name' => 'Meter Kubik (m3)'],
            ['code' => 'KEPING', 'name' => 'Keping'],
            ['code' => 'DUS', 'name' => 'Dus / Box'],
            ['code' => 'CM', 'name' => 'Centimeter'],
            ['code' => 'METER', 'name' => 'Meter'],
            ['code' => 'BTG', 'name' => 'Batang'],
            ['code' => 'ROLL', 'name' => 'Roll / Gulung'],
            ['code' => 'PETI', 'name' => 'Peti (30 Kg)'],
            ['code' => 'LEMBAR', 'name' => 'Lembar'],
        ];

        foreach ($units as $unit) {
            Unit::query()->updateOrCreate(['code' => $unit['code']], ['name' => $unit['name']]);
        }

        // 2. Categories (Parent & Sub-Categories)
        $categoryTree = [
            'Bahan Dasar & Pasangan' => ['Semen & Mortar', 'Bata & Hebel'],
            'Lantai & Finishing' => ['Keramik & Granit', 'Cat & Pelapis'],
            'Plumbing & Sanitasi' => ['Pipa PVC & Fitting'],
            'Besi, Logam & Pengikat' => ['Paku, Baut & Kawat', 'Seng & Atap'],
            'Kelistrikan' => ['Kabel & Instalasi'],
        ];

        foreach ($categoryTree as $parentName => $children) {
            $parent = Category::query()->firstOrCreate([
                'parent_id' => null,
                'name' => $parentName,
            ]);

            foreach ($children as $childName) {
                Category::query()->firstOrCreate([
                    'parent_id' => $parent->id,
                    'name' => $childName,
                ]);
            }
        }

        // 3. Suppliers
        $suppliers = [
            [
                'code' => 'SUP-001',
                'name' => 'PT Semen Tiga Roda Distribusi Bekasi',
                'phone' => '021-8901234',
                'address' => 'Kawasan Industri Jababeka Tahap II, Cikarang',
                'default_payment_terms_days' => 14,
            ],
            [
                'code' => 'SUP-002',
                'name' => 'CV Rucika Nusantara Pipe',
                'phone' => '021-8912233',
                'address' => 'Jl. Raya Narogong KM 12, Bekasi',
                'default_payment_terms_days' => 30,
            ],
            [
                'code' => 'SUP-003',
                'name' => 'PT Mulia Keramik Indahraya',
                'phone' => '021-8934455',
                'address' => 'Lemahabang, Cikarang Timur, Bekasi',
                'default_payment_terms_days' => 30,
            ],
            [
                'code' => 'SUP-004',
                'name' => 'PD Baja Makmur Paku & Besi',
                'phone' => '021-8845566',
                'address' => 'Jl. Sultan Agung KM 28, Medan Satria, Bekasi',
                'default_payment_terms_days' => 14,
            ],
            [
                'code' => 'SUP-005',
                'name' => 'UD Bata Merah & Hebel Karawang',
                'phone' => '0813-1122-3344',
                'address' => 'Telukjambe Barat, Karawang',
                'default_payment_terms_days' => 0,
            ],
        ];

        foreach ($suppliers as $sup) {
            Supplier::query()->updateOrCreate(
                ['code' => $sup['code']],
                [
                    'name' => $sup['name'],
                    'phone' => $sup['phone'],
                    'address' => $sup['address'],
                    'default_payment_terms_days' => $sup['default_payment_terms_days'],
                    'is_active' => true,
                ]
            );
        }

        // 4. Customers (RETAIL, TUKANG, KONTRAKTOR)
        $customers = [
            [
                'code' => 'CUST-UMUM',
                'name' => 'Pelanggan Umum (Tunai)',
                'phone' => null,
                'address' => '-',
                'tier' => CustomerTier::RETAIL,
                'credit_limit' => 0.00,
            ],
            [
                'code' => 'CUST-001',
                'name' => 'Bpk. H. Bambang (Proyek Rumah Blok C4)',
                'phone' => '0811-900-2211',
                'address' => 'Perum Telaga Harapan Blok C4 No. 12, Cibitung',
                'tier' => CustomerTier::RETAIL,
                'credit_limit' => 10000000.00,
            ],
            [
                'code' => 'TKG-001',
                'name' => 'Kang Asep (Tukang Harian Cikarang)',
                'phone' => '0857-1234-5678',
                'address' => 'Kp. Pasir Gombong, Cikarang Utara',
                'tier' => CustomerTier::TUKANG,
                'credit_limit' => 3000000.00,
            ],
            [
                'code' => 'TKG-002',
                'name' => 'Mas Wahyu (Mandor Borongan)',
                'phone' => '0856-9876-5432',
                'address' => 'Perum Villa Mutiara Cibitung',
                'tier' => CustomerTier::TUKANG,
                'credit_limit' => 7500000.00,
            ],
            [
                'code' => 'KTR-001',
                'name' => 'CV Bangun Karya Mandiri (Pemborong Klaster)',
                'phone' => '0812-8000-7788',
                'address' => 'Ruko Sentra Grosir Cikarang Blok A2',
                'tier' => CustomerTier::KONTRAKTOR,
                'credit_limit' => 50000000.00,
            ],
            [
                'code' => 'KTR-002',
                'name' => 'PT Griya Pratama Konstruksi',
                'phone' => '021-8990-1122',
                'address' => 'Kawasan Delta Silicon 3, Lippo Cikarang',
                'tier' => CustomerTier::KONTRAKTOR,
                'credit_limit' => 100000000.00,
            ],
        ];

        foreach ($customers as $cust) {
            Customer::query()->updateOrCreate(
                ['code' => $cust['code']],
                [
                    'name' => $cust['name'],
                    'phone' => $cust['phone'],
                    'address' => $cust['address'],
                    'tier' => $cust['tier'],
                    'credit_limit' => $cust['credit_limit'],
                    'is_active' => true,
                ]
            );
        }
    }
}
