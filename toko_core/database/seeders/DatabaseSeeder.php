<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the Multi-Branch Building Material Store database.
     */
    public function run(): void
    {
        DB::transaction(function () {
            $this->call([
                BranchAndUserSeeder::class,
                MasterCatalogSeeder::class,
                BuildingMaterialProductSeeder::class,
            ]);
        });
    }
}
