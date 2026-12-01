<?php

namespace Database\Seeders;

use App\Models\SubscriptionPlan;
use Illuminate\Database\Seeder;

class SubscriptionPlanSeeder extends Seeder
{
    /**
     * Seed Restora subscription plans.
     */
    public function run(): void
    {
        $plans = [
            [
                'name' => 'Basic',
                'slug' => 'basic',
                'price_monthly' => 15000,
                'price_yearly' => 150000,
                'currency' => 'PKR',
                'features' => [
                    'Hotel / restaurant operations management',
                    'Staff, menu, tables, and order boards',
                    'Owner and ops console access',
                ],
                'default_discount_percent' => 0,
                'is_active' => true,
            ],
            [
                'name' => 'Pro',
                'slug' => 'pro',
                'price_monthly' => 35000,
                'price_yearly' => 350000,
                'currency' => 'PKR',
                'features' => [
                    'Everything in Basic',
                    'Customer QR code scanning at tables',
                    'Guest menu browsing and food ordering',
                ],
                'default_discount_percent' => 0,
                'is_active' => true,
            ],
            [
                'name' => 'Plus',
                'slug' => 'plus',
                'price_monthly' => 75000,
                'price_yearly' => 750000,
                'currency' => 'PKR',
                'features' => [
                    'Everything in Pro',
                    'Computer-vision camera monitoring',
                    'Activity insights across the restaurant floor',
                ],
                'default_discount_percent' => 0,
                'is_active' => true,
            ],
        ];

        foreach ($plans as $plan) {
            SubscriptionPlan::query()->updateOrCreate(
                ['slug' => $plan['slug']],
                $plan,
            );
        }
    }
}
