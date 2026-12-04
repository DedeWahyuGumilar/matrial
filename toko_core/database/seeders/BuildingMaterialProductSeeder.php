<?php

namespace Database\Seeders;

use App\Enums\CustomerTier;
use App\Enums\MovementType;
use App\Models\Branch;
use App\Models\Category;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\ProductOffcut;
use App\Models\ProductPrice;
use App\Models\ProductUom;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Seeder;

class BuildingMaterialProductSeeder extends Seeder
{
    public function run(): void
    {
        $owner = User::query()->where('username', 'owner')->firstOrFail();
        $branch2 = Branch::query()->where('code', 'TOKO-02')->firstOrFail();

        $units = Unit::query()->pluck('id', 'code');
        $categories = Category::query()->pluck('id', 'name');
        $warehouses = Warehouse::withoutBranchScope()->get()->keyBy('code');

        $catalog = [
            // 1. SEMEN (Cement - Eceran Kg & Utuh Sak 50Kg)
            [
                'short_code' => 'SMN-TR50',
                'sku' => '8991001500011',
                'name' => 'Semen Tiga Roda PCC 50 Kg',
                'category' => 'Semen & Mortar',
                'base_unit' => 'KG',
                'is_cuttable' => false,
                'standard_length_base' => null,
                'min_usable_offcut_base' => null,
                'min_stock_alert_base' => 1000.0000, // 20 Sak
                'weighted_avg_cost' => 1160.00, // Rp 58.000 / Sak
                'uoms' => [
                    [
                        'unit' => 'KG',
                        'rate' => 1.0000,
                        'is_base' => true,
                        'default_sell' => false,
                        'default_buy' => false,
                        'prices' => ['RETAIL' => 2000, 'TUKANG' => 1800, 'KONTRAKTOR' => 1600],
                        'min_margin_pct' => 8.00,
                    ],
                    [
                        'unit' => 'SAK',
                        'rate' => 50.0000,
                        'is_base' => false,
                        'default_sell' => true,
                        'default_buy' => true,
                        'prices' => ['RETAIL' => 66000, 'TUKANG' => 64500, 'KONTRAKTOR' => 63000],
                        'branch_overrides' => [
                            $branch2->id => ['RETAIL' => 67000, 'TUKANG' => 65500, 'KONTRAKTOR' => 64000],
                        ],
                        'min_margin_pct' => 5.00,
                    ],
                ],
                'initial_stocks' => [
                    'T1-ETALASE' => 1500.0000, // 30 Sak
                    'T1-GDG' => 10000.0000,    // 200 Sak
                    'T2-ETALASE' => 1000.0000, // 20 Sak
                    'T2-GDG' => 6000.0000,     // 120 Sak
                ],
            ],
            [
                'short_code' => 'SMN-GR40',
                'sku' => '8991001400022',
                'name' => 'Semen Gresik PPC 40 Kg',
                'category' => 'Semen & Mortar',
                'base_unit' => 'SAK',
                'is_cuttable' => false,
                'standard_length_base' => null,
                'min_usable_offcut_base' => null,
                'min_stock_alert_base' => 25.0000,
                'weighted_avg_cost' => 49500.00,
                'uoms' => [
                    [
                        'unit' => 'SAK',
                        'rate' => 1.0000,
                        'is_base' => true,
                        'default_sell' => true,
                        'default_buy' => true,
                        'prices' => ['RETAIL' => 56000, 'TUKANG' => 54500, 'KONTRAKTOR' => 53000],
                        'min_margin_pct' => 5.00,
                    ],
                ],
                'initial_stocks' => [
                    'T1-ETALASE' => 40.0000,
                    'T1-GDG' => 180.0000,
                    'T2-ETALASE' => 30.0000,
                    'T2-GDG' => 120.0000,
                ],
            ],

            // 2. BATA & HEBEL (Bricks - Biji & Kubik)
            [
                'short_code' => 'BATA-MRH',
                'sku' => null,
                'name' => 'Bata Merah Press Jumbo Karawang',
                'category' => 'Bata & Hebel',
                'base_unit' => 'BIJI',
                'is_cuttable' => false,
                'standard_length_base' => null,
                'min_usable_offcut_base' => null,
                'min_stock_alert_base' => 1000.0000,
                'weighted_avg_cost' => 650.00,
                'uoms' => [
                    [
                        'unit' => 'BIJI',
                        'rate' => 1.0000,
                        'is_base' => true,
                        'default_sell' => true,
                        'default_buy' => true,
                        'prices' => ['RETAIL' => 900, 'TUKANG' => 850, 'KONTRAKTOR' => 800],
                        'min_margin_pct' => 10.00,
                    ],
                ],
                'initial_stocks' => [
                    'T1-GDG' => 12000.0000,
                    'T2-GDG' => 8000.0000,
                ],
            ],
            [
                'short_code' => 'HBL-10',
                'sku' => '8992002100601',
                'name' => 'Bata Ringan Hebel 10 cm (60x20x10)',
                'category' => 'Bata & Hebel',
                'base_unit' => 'BIJI',
                'is_cuttable' => false,
                'standard_length_base' => null,
                'min_usable_offcut_base' => null,
                'min_stock_alert_base' => 166.0000, // 2 Kubik
                'weighted_avg_cost' => 6250.00, // Rp 518.750 / Kubik (83 biji)
                'uoms' => [
                    [
                        'unit' => 'BIJI',
                        'rate' => 1.0000,
                        'is_base' => true,
                        'default_sell' => false,
                        'default_buy' => false,
                        'prices' => ['RETAIL' => 8000, 'TUKANG' => 7500, 'KONTRAKTOR' => 7200],
                        'min_margin_pct' => 6.00,
                    ],
                    [
                        'unit' => 'KUBIK',
                        'rate' => 83.0000,
                        'is_base' => false,
                        'default_sell' => true,
                        'default_buy' => true,
                        'prices' => ['RETAIL' => 585000, 'TUKANG' => 570000, 'KONTRAKTOR' => 555000],
                        'min_margin_pct' => 5.00,
                    ],
                ],
                'initial_stocks' => [
                    'T1-GDG' => 1660.0000, // 20 Kubik
                    'T2-GDG' => 996.0000,  // 12 Kubik
                ],
            ],

            // 3. KERAMIK & GRANIT (Ceramics - Keping & Dus)
            [
                'short_code' => 'KRM-ML40',
                'sku' => '8993003404011',
                'name' => 'Keramik Mulia Putih Polos 40x40 KW1',
                'category' => 'Keramik & Granit',
                'base_unit' => 'KEPING',
                'is_cuttable' => false,
                'standard_length_base' => null,
                'min_usable_offcut_base' => null,
                'min_stock_alert_base' => 60.0000, // 10 Dus
                'weighted_avg_cost' => 8000.00, // Rp 48.000 / Dus (isi 6 keping)
                'uoms' => [
                    [
                        'unit' => 'KEPING',
                        'rate' => 1.0000,
                        'is_base' => true,
                        'default_sell' => false,
                        'default_buy' => false,
                        'prices' => ['RETAIL' => 11000, 'TUKANG' => 10000, 'KONTRAKTOR' => 9500],
                        'min_margin_pct' => 8.00,
                    ],
                    [
                        'unit' => 'DUS',
                        'rate' => 6.0000,
                        'is_base' => false,
                        'default_sell' => true,
                        'default_buy' => true,
                        'prices' => ['RETAIL' => 58000, 'TUKANG' => 56000, 'KONTRAKTOR' => 54000],
                        'min_margin_pct' => 6.00,
                    ],
                ],
                'initial_stocks' => [
                    'T1-ETALASE' => 90.0000,  // 15 Dus
                    'T1-GDG' => 600.0000,     // 100 Dus
                    'T2-ETALASE' => 60.0000,  // 10 Dus
                    'T2-GDG' => 360.0000,     // 60 Dus
                ],
            ],
            [
                'short_code' => 'GRN-60',
                'sku' => '8993003606022',
                'name' => 'Granit Tile Cream Polos 60x60 (Isi 4 Keping)',
                'category' => 'Keramik & Granit',
                'base_unit' => 'KEPING',
                'is_cuttable' => false,
                'standard_length_base' => null,
                'min_usable_offcut_base' => null,
                'min_stock_alert_base' => 40.0000, // 10 Dus
                'weighted_avg_cost' => 33000.00, // Rp 132.000 / Dus
                'uoms' => [
                    [
                        'unit' => 'KEPING',
                        'rate' => 1.0000,
                        'is_base' => true,
                        'default_sell' => false,
                        'default_buy' => false,
                        'prices' => ['RETAIL' => 42500, 'TUKANG' => 40000, 'KONTRAKTOR' => 38500],
                        'min_margin_pct' => 8.00,
                    ],
                    [
                        'unit' => 'DUS',
                        'rate' => 4.0000,
                        'is_base' => false,
                        'default_sell' => true,
                        'default_buy' => true,
                        'prices' => ['RETAIL' => 158000, 'TUKANG' => 152000, 'KONTRAKTOR' => 147000],
                        'min_margin_pct' => 6.00,
                    ],
                ],
                'initial_stocks' => [
                    'T1-ETALASE' => 48.0000,
                    'T1-GDG' => 320.0000,
                    'T2-ETALASE' => 32.0000,
                    'T2-GDG' => 200.0000,
                ],
            ],

            // 4. BARANG POTONGAN: PIPA PVC & KABEL (is_cuttable = 1, Base Unit = CM)
            [
                'short_code' => 'PVC-RCK4',
                'sku' => '8994004004001',
                'name' => 'Pipa PVC Rucika AW 4 Inch (4 Meter)',
                'category' => 'Pipa PVC & Fitting',
                'base_unit' => 'CM',
                'is_cuttable' => true,
                'standard_length_base' => 400.0000,
                'min_usable_offcut_base' => 50.0000,
                'min_stock_alert_base' => 2000.0000, // 5 Batang
                'weighted_avg_cost' => 420.00, // Rp 168.000 / Batang (400 cm)
                'uoms' => [
                    [
                        'unit' => 'CM',
                        'rate' => 1.0000,
                        'is_base' => true,
                        'default_sell' => false,
                        'default_buy' => false,
                        'prices' => ['RETAIL' => 600, 'TUKANG' => 550, 'KONTRAKTOR' => 525],
                        'min_margin_pct' => 10.00,
                    ],
                    [
                        'unit' => 'METER',
                        'rate' => 100.0000,
                        'is_base' => false,
                        'default_sell' => false,
                        'default_buy' => false,
                        'prices' => ['RETAIL' => 55000, 'TUKANG' => 52000, 'KONTRAKTOR' => 49500],
                        'min_margin_pct' => 8.00,
                    ],
                    [
                        'unit' => 'BTG',
                        'rate' => 400.0000,
                        'is_base' => false,
                        'default_sell' => true,
                        'default_buy' => true,
                        'prices' => ['RETAIL' => 205000, 'TUKANG' => 198000, 'KONTRAKTOR' => 190000],
                        'min_margin_pct' => 6.00,
                    ],
                ],
                'initial_stocks' => [
                    'T1-ETALASE' => 4000.0000, // 10 Batang utuh
                    'T1-GDG' => 16000.0000,    // 40 Batang utuh
                    'T2-ETALASE' => 3200.0000, // 8 Batang utuh
                    'T2-GDG' => 10000.0000,    // 25 Batang utuh
                ],
                'sample_offcuts' => [
                    ['warehouse' => 'T1-ETALASE', 'length_base' => 150.0000, 'source_reference' => 'SEED-POT-01'],
                    ['warehouse' => 'T1-ETALASE', 'length_base' => 250.0000, 'source_reference' => 'SEED-POT-02'],
                    ['warehouse' => 'T2-ETALASE', 'length_base' => 200.0000, 'source_reference' => 'SEED-POT-03'],
                ],
            ],
            [
                'short_code' => 'PVC-RCK34',
                'sku' => '8994004000752',
                'name' => 'Pipa PVC Rucika AW 3/4 Inch (4 Meter)',
                'category' => 'Pipa PVC & Fitting',
                'base_unit' => 'CM',
                'is_cuttable' => true,
                'standard_length_base' => 400.0000,
                'min_usable_offcut_base' => 50.0000,
                'min_stock_alert_base' => 4000.0000, // 10 Batang
                'weighted_avg_cost' => 75.00, // Rp 30.000 / Batang
                'uoms' => [
                    [
                        'unit' => 'CM',
                        'rate' => 1.0000,
                        'is_base' => true,
                        'default_sell' => false,
                        'default_buy' => false,
                        'prices' => ['RETAIL' => 120, 'TUKANG' => 105, 'KONTRAKTOR' => 95],
                        'min_margin_pct' => 10.00,
                    ],
                    [
                        'unit' => 'METER',
                        'rate' => 100.0000,
                        'is_base' => false,
                        'default_sell' => false,
                        'default_buy' => false,
                        'prices' => ['RETAIL' => 10500, 'TUKANG' => 9500, 'KONTRAKTOR' => 9000],
                        'min_margin_pct' => 8.00,
                    ],
                    [
                        'unit' => 'BTG',
                        'rate' => 400.0000,
                        'is_base' => false,
                        'default_sell' => true,
                        'default_buy' => true,
                        'prices' => ['RETAIL' => 38000, 'TUKANG' => 36000, 'KONTRAKTOR' => 34500],
                        'min_margin_pct' => 6.00,
                    ],
                ],
                'initial_stocks' => [
                    'T1-ETALASE' => 8000.0000, // 20 Batang
                    'T1-GDG' => 32000.0000,    // 80 Batang
                    'T2-ETALASE' => 6000.0000, // 15 Batang
                    'T2-GDG' => 20000.0000,    // 50 Batang
                ],
                'sample_offcuts' => [
                    ['warehouse' => 'T1-ETALASE', 'length_base' => 180.0000, 'source_reference' => 'SEED-POT-04'],
                ],
            ],
            [
                'short_code' => 'KBL-ETM215',
                'sku' => '8995005215501',
                'name' => 'Kabel Listrik Eterna NYM 2x1.5mm (Roll 50m)',
                'category' => 'Kabel & Instalasi',
                'base_unit' => 'CM',
                'is_cuttable' => true,
                'standard_length_base' => 5000.0000,
                'min_usable_offcut_base' => 100.0000,
                'min_stock_alert_base' => 10000.0000, // 2 Roll
                'weighted_avg_cost' => 88.00, // Rp 440.000 / Roll
                'uoms' => [
                    [
                        'unit' => 'CM',
                        'rate' => 1.0000,
                        'is_base' => true,
                        'default_sell' => false,
                        'default_buy' => false,
                        'prices' => ['RETAIL' => 120, 'TUKANG' => 110, 'KONTRAKTOR' => 105],
                        'min_margin_pct' => 10.00,
                    ],
                    [
                        'unit' => 'METER',
                        'rate' => 100.0000,
                        'is_base' => false,
                        'default_sell' => true,
                        'default_buy' => false,
                        'prices' => ['RETAIL' => 11500, 'TUKANG' => 10500, 'KONTRAKTOR' => 10000],
                        'min_margin_pct' => 8.00,
                    ],
                    [
                        'unit' => 'ROLL',
                        'rate' => 5000.0000,
                        'is_base' => false,
                        'default_sell' => false,
                        'default_buy' => true,
                        'prices' => ['RETAIL' => 515000, 'TUKANG' => 495000, 'KONTRAKTOR' => 480000],
                        'min_margin_pct' => 5.00,
                    ],
                ],
                'initial_stocks' => [
                    'T1-ETALASE' => 15000.0000, // 3 Roll
                    'T1-GDG' => 40000.0000,     // 8 Roll
                    'T2-ETALASE' => 10000.0000, // 2 Roll
                    'T2-GDG' => 25000.0000,     // 5 Roll
                ],
                'sample_offcuts' => [
                    ['warehouse' => 'T1-ETALASE', 'length_base' => 1200.0000, 'source_reference' => 'SEED-POT-05'], // 12m potongan kabel
                ],
            ],

            // 5. PAKU TIMBANGAN (Nails by Weight - Gram, Kg, Peti 30Kg)
            [
                'short_code' => 'PAKU-5',
                'sku' => null,
                'name' => 'Paku Kayu Biasa 5 cm (Curah/Timbang)',
                'category' => 'Paku, Baut & Kawat',
                'base_unit' => 'GRAM',
                'is_cuttable' => false,
                'standard_length_base' => null,
                'min_usable_offcut_base' => null,
                'min_stock_alert_base' => 10000.0000, // 10 Kg
                'weighted_avg_cost' => 15.50, // Rp 15.500 / Kg
                'uoms' => [
                    [
                        'unit' => 'GRAM',
                        'rate' => 1.0000,
                        'is_base' => true,
                        'default_sell' => false,
                        'default_buy' => false,
                        'prices' => ['RETAIL' => 25, 'TUKANG' => 22, 'KONTRAKTOR' => 20],
                        'min_margin_pct' => 10.00,
                    ],
                    [
                        'unit' => 'KG',
                        'rate' => 1000.0000,
                        'is_base' => false,
                        'default_sell' => true,
                        'default_buy' => false,
                        'prices' => ['RETAIL' => 21000, 'TUKANG' => 19500, 'KONTRAKTOR' => 18500],
                        'min_margin_pct' => 8.00,
                    ],
                    [
                        'unit' => 'PETI',
                        'rate' => 30000.0000,
                        'is_base' => false,
                        'default_sell' => false,
                        'default_buy' => true,
                        'prices' => ['RETAIL' => 565000, 'TUKANG' => 545000, 'KONTRAKTOR' => 530000],
                        'min_margin_pct' => 5.00,
                    ],
                ],
                'initial_stocks' => [
                    'T1-ETALASE' => 30000.0000,  // 30 Kg (1 Peti buka di etalase)
                    'T1-GDG' => 150000.0000,     // 150 Kg (5 Peti)
                    'T2-ETALASE' => 30000.0000,  // 30 Kg
                    'T2-GDG' => 90000.0000,      // 90 Kg (3 Peti)
                ],
            ],
            [
                'short_code' => 'PAKU-7',
                'sku' => null,
                'name' => 'Paku Kayu Biasa 7 cm (Curah/Timbang)',
                'category' => 'Paku, Baut & Kawat',
                'base_unit' => 'GRAM',
                'is_cuttable' => false,
                'standard_length_base' => null,
                'min_usable_offcut_base' => null,
                'min_stock_alert_base' => 10000.0000,
                'weighted_avg_cost' => 15.00, // Rp 15.000 / Kg
                'uoms' => [
                    [
                        'unit' => 'GRAM',
                        'rate' => 1.0000,
                        'is_base' => true,
                        'default_sell' => false,
                        'default_buy' => false,
                        'prices' => ['RETAIL' => 24, 'TUKANG' => 21, 'KONTRAKTOR' => 19],
                        'min_margin_pct' => 10.00,
                    ],
                    [
                        'unit' => 'KG',
                        'rate' => 1000.0000,
                        'is_base' => false,
                        'default_sell' => true,
                        'default_buy' => false,
                        'prices' => ['RETAIL' => 20500, 'TUKANG' => 19000, 'KONTRAKTOR' => 18000],
                        'min_margin_pct' => 8.00,
                    ],
                    [
                        'unit' => 'PETI',
                        'rate' => 30000.0000,
                        'is_base' => false,
                        'default_sell' => false,
                        'default_buy' => true,
                        'prices' => ['RETAIL' => 555000, 'TUKANG' => 535000, 'KONTRAKTOR' => 520000],
                        'min_margin_pct' => 5.00,
                    ],
                ],
                'initial_stocks' => [
                    'T1-ETALASE' => 30000.0000,
                    'T1-GDG' => 120000.0000,
                    'T2-ETALASE' => 25000.0000,
                    'T2-GDG' => 90000.0000,
                ],
            ],
        ];

        foreach ($catalog as $item) {
            $product = Product::query()->updateOrCreate(
                ['short_code' => $item['short_code']],
                [
                    'category_id' => $categories[$item['category']] ?? null,
                    'sku' => $item['sku'],
                    'name' => $item['name'],
                    'base_unit_id' => $units[$item['base_unit']],
                    'is_cuttable' => $item['is_cuttable'],
                    'standard_length_base' => $item['standard_length_base'],
                    'min_usable_offcut_base' => $item['min_usable_offcut_base'],
                    'min_stock_alert_base' => $item['min_stock_alert_base'],
                    'weighted_avg_cost' => $item['weighted_avg_cost'],
                    'is_active' => true,
                ]
            );

            // UoMs & Tiered Prices
            foreach ($item['uoms'] as $uomData) {
                $uom = ProductUom::query()->updateOrCreate(
                    [
                        'product_id' => $product->id,
                        'unit_id' => $units[$uomData['unit']],
                    ],
                    [
                        'conversion_rate' => $uomData['rate'],
                        'is_base_unit' => $uomData['is_base'],
                        'is_default_sell' => $uomData['default_sell'],
                        'is_default_purchase' => $uomData['default_buy'],
                    ]
                );

                // Global prices (branch_id = NULL)
                foreach ($uomData['prices'] as $tier => $price) {
                    ProductPrice::query()->updateOrCreate(
                        [
                            'product_uom_id' => $uom->id,
                            'branch_id' => null,
                            'customer_tier' => CustomerTier::from($tier),
                        ],
                        [
                            'sell_price' => $price,
                            'min_margin_pct' => $uomData['min_margin_pct'],
                        ]
                    );
                }

                // Optional per-branch price overrides
                if (! empty($uomData['branch_overrides'])) {
                    foreach ($uomData['branch_overrides'] as $branchId => $tierPrices) {
                        foreach ($tierPrices as $tier => $price) {
                            ProductPrice::query()->updateOrCreate(
                                [
                                    'product_uom_id' => $uom->id,
                                    'branch_id' => $branchId,
                                    'customer_tier' => CustomerTier::from($tier),
                                ],
                                [
                                    'sell_price' => $price,
                                    'min_margin_pct' => $uomData['min_margin_pct'],
                                ]
                            );
                        }
                    }
                }
            }

            // Initial Warehouse Stocks & Append-Only Stock Movements
            foreach ($item['initial_stocks'] as $whCode => $baseQty) {
                $warehouse = $warehouses[$whCode];

                $stock = InventoryStock::query()->firstOrCreate(
                    [
                        'product_id' => $product->id,
                        'warehouse_id' => $warehouse->id,
                    ],
                    [
                        'base_qty' => $baseQty,
                        'reserved_base_qty' => 0.0000,
                        'min_warehouse_qty_base' => $item['min_stock_alert_base'] / 2,
                    ]
                );

                $hasInitialMovement = StockMovement::query()
                    ->where('product_id', $product->id)
                    ->where('warehouse_id', $warehouse->id)
                    ->where('reference_type', 'seed_initial_stock')
                    ->exists();

                if (! $hasInitialMovement) {
                    StockMovement::query()->create([
                        'product_id' => $product->id,
                        'warehouse_id' => $warehouse->id,
                        'movement_type' => MovementType::ADJUSTMENT,
                        'reference_type' => 'seed_initial_stock',
                        'reference_id' => $stock->id,
                        'base_qty_delta' => $baseQty,
                        'balance_after' => $baseQty,
                        'notes' => 'Saldo stok awal opname pembukaan gudang',
                        'created_by' => $owner->id,
                    ]);
                }
            }

            // Sample Offcuts for cuttable products
            if (! empty($item['sample_offcuts'])) {
                foreach ($item['sample_offcuts'] as $offcutData) {
                    $warehouse = $warehouses[$offcutData['warehouse']];
                    ProductOffcut::query()->firstOrCreate(
                        [
                            'product_id' => $product->id,
                            'warehouse_id' => $warehouse->id,
                            'source_reference' => $offcutData['source_reference'],
                        ],
                        [
                            'length_base' => $offcutData['length_base'],
                            'status' => 'AVAILABLE',
                        ]
                    );
                }
            }
        }
    }
}
