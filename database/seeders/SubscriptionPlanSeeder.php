<?php

namespace Database\Seeders;

use App\Models\SubscriptionPlan;
use Illuminate\Database\Seeder;

class SubscriptionPlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            [
                'name' => 'Starter',
                'slug' => 'starter',
                'price_monthly' => 9999,
                'features' => ['Up to 15 tables', 'QR ordering', 'Kitchen + waiter boards'],
            ],
            [
                'name' => 'Growth',
                'slug' => 'growth',
                'price_monthly' => 19999,
                'features' => ['Unlimited tables', 'Guest games', 'Floor manager workflow', 'Priority support'],
            ],
            [
                'name' => 'Enterprise',
                'slug' => 'enterprise',
                'price_monthly' => 39999,
                'features' => ['Multi-branch ready', 'Custom branding', 'Dedicated success manager'],
            ],
        ];

        foreach ($plans as $plan) {
            SubscriptionPlan::query()->updateOrCreate(
                ['slug' => $plan['slug']],
                [
                    'name' => $plan['name'],
                    'price_monthly' => $plan['price_monthly'],
                    'currency' => 'PKR',
                    'features' => $plan['features'],
                    'is_active' => true,
                ]
            );
        }
    }
}
