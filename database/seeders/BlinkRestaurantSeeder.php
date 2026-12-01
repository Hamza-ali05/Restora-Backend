<?php

namespace Database\Seeders;

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\UserRole;
use App\Models\DiningTable;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BlinkRestaurantSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $tenant = Tenant::query()->updateOrCreate(
                ['slug' => 'blink'],
                [
                    'name' => 'Blink',
                    'contact_number' => '0300-1234567',
                    'other_contact_number' => '0301-7654321',
                    'email' => 'owner@blink.restora.test',
                    'location' => 'Karachi — Clifton',
                    'is_active' => true,
                ]
            );

            $staff = [
                ['email' => 'owner@blink.restora.test', 'first' => 'Blink', 'last' => 'Owner', 'role' => UserRole::TenantOwner, 'mobile' => '03001234567'],
                ['email' => 'admin@blink.restora.test', 'first' => 'Ayesha', 'last' => 'Admin', 'role' => UserRole::Admin, 'mobile' => '03011234567'],
                ['email' => 'floor@blink.restora.test', 'first' => 'Farhan', 'last' => 'Manager', 'role' => UserRole::Manager, 'mobile' => '03021234567'],
                ['email' => 'kitchen@blink.restora.test', 'first' => 'Kamran', 'last' => 'Chef', 'role' => UserRole::Kitchen, 'mobile' => '03031234567'],
                ['email' => 'waiter@blink.restora.test', 'first' => 'Waleed', 'last' => 'Waiter', 'role' => UserRole::Waiter, 'mobile' => '03041234567'],
            ];

            foreach ($staff as $row) {
                User::query()->updateOrCreate(
                    ['email' => $row['email']],
                    [
                        'tenant_id' => $tenant->id,
                        'first_name' => $row['first'],
                        'last_name' => $row['last'],
                        'mobile_number' => $row['mobile'],
                        'password' => 'P@ssword123',
                        'role' => $row['role'],
                        'email_verified_at' => now(),
                    ]
                );
            }

            $plan = SubscriptionPlan::query()->where('slug', 'growth')->firstOrFail();

            $subscription = TenantSubscription::query()->updateOrCreate(
                ['tenant_id' => $tenant->id],
                [
                    'subscription_plan_id' => $plan->id,
                    'status' => SubscriptionStatus::PastDue,
                    'starts_at' => now()->subMonths(2),
                    'ends_at' => now()->addDays(5),
                    'renews_at' => now()->subDays(3),
                ]
            );

            SubscriptionPayment::query()->updateOrCreate(
                [
                    'tenant_subscription_id' => $subscription->id,
                    'period_start' => now()->subMonth()->startOfMonth()->toDateString(),
                ],
                [
                    'tenant_id' => $tenant->id,
                    'amount' => $plan->price_monthly,
                    'currency' => 'PKR',
                    'period_end' => now()->subMonth()->endOfMonth()->toDateString(),
                    'paid_at' => null,
                    'due_at' => now()->subDays(5),
                    'status' => PaymentStatus::Late,
                    'note' => 'Overdue Growth plan invoice',
                ]
            );

            SubscriptionPayment::query()->updateOrCreate(
                [
                    'tenant_subscription_id' => $subscription->id,
                    'period_start' => now()->subMonths(2)->startOfMonth()->toDateString(),
                ],
                [
                    'tenant_id' => $tenant->id,
                    'amount' => $plan->price_monthly,
                    'currency' => 'PKR',
                    'period_end' => now()->subMonths(2)->endOfMonth()->toDateString(),
                    'paid_at' => now()->subMonths(2)->addDays(2),
                    'due_at' => now()->subMonths(2)->endOfMonth(),
                    'status' => PaymentStatus::Paid,
                    'note' => 'Paid invoice',
                ]
            );

            foreach ([
                ['T1', 'Window Booth 1', 4],
                ['T2', 'Window Booth 2', 4],
                ['T3', 'Garden Table 3', 6],
                ['T4', 'Family Table 4', 8],
            ] as [$code, $label, $capacity]) {
                DiningTable::query()->updateOrCreate(
                    ['tenant_id' => $tenant->id, 'code' => $code],
                    [
                        'label' => $label,
                        'capacity' => $capacity,
                        'qr_token' => (string) Str::uuid(),
                        'is_active' => true,
                    ]
                );
            }

            // Stable QR for demos / docs
            $demoTable = DiningTable::query()->where('tenant_id', $tenant->id)->where('code', 'T1')->first();
            if ($demoTable) {
                $demoTable->qr_token = '11111111-1111-1111-1111-111111111111';
                $demoTable->save();
            }

            $starters = MenuCategory::query()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'name' => 'Starters'],
                ['sort_order' => 1, 'is_active' => true]
            );
            $mains = MenuCategory::query()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'name' => 'Mains'],
                ['sort_order' => 2, 'is_active' => true]
            );
            $drinks = MenuCategory::query()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'name' => 'Drinks'],
                ['sort_order' => 3, 'is_active' => true]
            );

            $items = [
                [$starters->id, 'Chicken Dynamite', 'Crispy bites with spicy mayo', 890, 12],
                [$starters->id, 'Loaded Fries', 'Cheese, jalapeño, ranch', 650, 10],
                [$mains->id, 'Blink Smash Burger', 'Double patty, cheddar, secret sauce', 1490, 18],
                [$mains->id, 'Truffle Pasta', 'Creamy mushrooms & parmesan', 1690, 20],
                [$mains->id, 'Grilled Tikka Platter', 'Served with naan & chutney', 1890, 22],
                [$drinks->id, 'Fresh Lime', 'Mint & soda', 350, 5],
                [$drinks->id, 'Iced Latte', 'House blend', 490, 6],
            ];

            foreach ($items as $index => [$categoryId, $name, $description, $price, $prep]) {
                MenuItem::query()->updateOrCreate(
                    ['tenant_id' => $tenant->id, 'name' => $name],
                    [
                        'menu_category_id' => $categoryId,
                        'description' => $description,
                        'price' => $price,
                        'prep_minutes' => $prep,
                        'is_available' => true,
                        'sort_order' => $index + 1,
                    ]
                );
            }
        });
    }
}
