<?php

namespace Database\Seeders;

use App\Models\Feature;
use Illuminate\Database\Seeder;

class FeatureSeeder extends Seeder
{
    public function run(): void
    {
        Feature::query()->updateOrCreate(
            ['slug' => 'mvp'],
            [
                'name' => 'MVP',
                'description' => 'Full Restora product — menu, floor, orders, kitchen, inventory, staff, and related operational tools.',
                'price_monthly' => 15000,
                'price_yearly' => 150000,
                'currency' => 'PKR',
                'is_active' => true,
                'sort_order' => 0,
            ]
        );
    }
}