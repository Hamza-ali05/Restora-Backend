<?php

namespace Database\Seeders;

use App\Enums\TableStatus;
use App\Enums\UserRole;
use App\Models\DiningTable;
use App\Models\Feature;
use App\Models\Floor;
use App\Models\MenuAddon;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TableMergeService;
use App\Services\TenantUrlBuilder;
use App\Support\TenantContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Demo tenant "Blink" with staff, menu, two floors of tables (including merges),
 * and printable customer QR links.
 *
 * Shared password for all seeded Blink accounts: P@ssword
 *
 * Sign-in allowed: superadmin@blink.com, admin@blink.com, manager@blink.com
 * Roster-only (cannot sign in): waiter@blink.com, kitchen@blink.com
 */
class BlinkDemoSeeder extends Seeder
{
    public const PASSWORD = 'P@ssword';

    public function run(): void
    {
        $tenant = $this->seedTenant();

        TenantContext::run($tenant, function (Tenant $tenant): void {
            $floors = $this->seedFloors($tenant);
            $this->seedUsers($tenant, $floors['ground']);
            $tables = $this->seedTables($tenant, $floors);
            $this->seedMerges($tables);
            $this->seedMenu($tenant);
            $this->printSummary($tenant, $tables);
        });
    }

    protected function seedTenant(): Tenant
    {
        $tenant = Tenant::query()->updateOrCreate(
            ['slug' => 'blink'],
            [
                'name' => 'Blink',
                'contact_number' => '03001234567',
                'other_contact_number' => '03007654321',
                'email' => 'hello@blink.com',
                'address_line_1' => '12 MM Alam Road',
                'address_line_2' => 'Gulberg III, Lahore',
                'contact_person_name' => 'Blink Owner',
                'owner_name' => 'Blink Owner',
                'owner_cnic' => '35202-1111111-1',
                'is_active' => true,
                'tax_rate_percent' => 16,
                'kitchen_sla_minutes' => 20,
                'games_enabled' => true,
                'show_table_label_in_games' => true,
            ]
        );

        if (! $tenant->restaurant_qr_token) {
            $tenant->forceFill(['restaurant_qr_token' => (string) Str::uuid()])->save();
        }

        $mvp = Feature::query()->where('slug', 'mvp')->first();
        if ($mvp) {
            $tenant->features()->syncWithoutDetaching([$mvp->id]);
        }

        return $tenant->fresh();
    }

    /**
     * @return array{ground: Floor, first: Floor}
     */
    protected function seedFloors(Tenant $tenant): array
    {
        $ground = Floor::query()->updateOrCreate(
            ['tenant_id' => $tenant->id, 'name' => 'Ground Floor'],
            ['sort_order' => 0, 'is_active' => true]
        );

        $first = Floor::query()->updateOrCreate(
            ['tenant_id' => $tenant->id, 'name' => 'First Floor'],
            ['sort_order' => 1, 'is_active' => true]
        );

        return ['ground' => $ground, 'first' => $first];
    }

    protected function seedUsers(Tenant $tenant, Floor $managerFloor): void
    {
        $password = Hash::make(self::PASSWORD);

        $accounts = [
            [
                'email' => 'superadmin@blink.com',
                'first_name' => 'Blink',
                'last_name' => 'Owner',
                'role' => UserRole::SuperAdmin,
                'mobile_number' => '03001110001',
                'cnic_number' => '35202-1110001-1',
                'floor_id' => null,
            ],
            [
                'email' => 'admin@blink.com',
                'first_name' => 'Blink',
                'last_name' => 'Admin',
                'role' => UserRole::Admin,
                'mobile_number' => '03001110002',
                'cnic_number' => '35202-1110002-1',
                'floor_id' => null,
            ],
            [
                'email' => 'manager@blink.com',
                'first_name' => 'Taimoor',
                'last_name' => 'Manager',
                'role' => UserRole::Manager,
                'mobile_number' => '03001110003',
                'cnic_number' => '35202-1110003-1',
                'floor_id' => $managerFloor->id,
            ],
            [
                'email' => 'waiter@blink.com',
                'first_name' => 'Ali',
                'last_name' => 'Waiter',
                'role' => UserRole::Waiter,
                'mobile_number' => '03001110004',
                'cnic_number' => '35202-1110004-1',
                'floor_id' => null,
            ],
            [
                'email' => 'kitchen@blink.com',
                'first_name' => 'Sara',
                'last_name' => 'Kitchen',
                'role' => UserRole::Kitchen,
                'mobile_number' => '03001110005',
                'cnic_number' => '35202-1110005-1',
                'floor_id' => null,
            ],
        ];

        foreach ($accounts as $account) {
            User::query()->updateOrCreate(
                ['email' => $account['email']],
                [
                    'tenant_id' => $tenant->id,
                    'first_name' => $account['first_name'],
                    'last_name' => $account['last_name'],
                    'mobile_number' => $account['mobile_number'],
                    'address' => 'Blink Restaurant, Gulberg III, Lahore',
                    'cnic_number' => $account['cnic_number'],
                    'password' => $password,
                    'role' => $account['role'],
                    'floor_id' => $account['floor_id'],
                    'is_active' => true,
                    'email_verified_at' => now(),
                    'must_change_password' => false,
                ]
            );
        }
    }

    /**
     * @param  array{ground: Floor, first: Floor}  $floors
     * @return array{ground: list<DiningTable>, first: list<DiningTable>}
     */
    protected function seedTables(Tenant $tenant, array $floors): array
    {
        $ground = $this->upsertFloorTables($tenant, $floors['ground'], [
            ['label' => 'G-1', 'capacity' => 2],
            ['label' => 'G-2', 'capacity' => 2],
            ['label' => 'G-3', 'capacity' => 4],
            ['label' => 'G-4', 'capacity' => 4],
            ['label' => 'G-5', 'capacity' => 4],
            ['label' => 'G-6', 'capacity' => 6],
        ]);

        $first = $this->upsertFloorTables($tenant, $floors['first'], [
            ['label' => 'F-1', 'capacity' => 2],
            ['label' => 'F-2', 'capacity' => 4],
            ['label' => 'F-3', 'capacity' => 4],
            ['label' => 'F-4', 'capacity' => 6],
            ['label' => 'F-5', 'capacity' => 4],
            ['label' => 'F-6', 'capacity' => 8],
        ]);

        return ['ground' => $ground, 'first' => $first];
    }

    /**
     * @param  list<array{label: string, capacity: int}>  $specs
     * @return list<DiningTable>
     */
    protected function upsertFloorTables(Tenant $tenant, Floor $floor, array $specs): array
    {
        $tables = [];

        foreach ($specs as $spec) {
            $existing = DiningTable::query()
                ->where('tenant_id', $tenant->id)
                ->where('floor_id', $floor->id)
                ->where('label', $spec['label'])
                ->first();

            if ($existing) {
                $existing->forceFill([
                    'code' => $spec['label'],
                    'capacity' => $spec['capacity'],
                    'is_active' => true,
                    'status' => $existing->status ?? TableStatus::Available,
                ])->save();
                $tables[] = $existing->fresh();

                continue;
            }

            $tables[] = DiningTable::query()->create([
                'tenant_id' => $tenant->id,
                'floor_id' => $floor->id,
                'label' => $spec['label'],
                'code' => $spec['label'],
                'capacity' => $spec['capacity'],
                'qr_token' => (string) Str::uuid(),
                'is_active' => true,
                'status' => TableStatus::Available,
                'status_changed_at' => now(),
            ]);
        }

        return $tables;
    }

    /**
     * @param  array{ground: list<DiningTable>, first: list<DiningTable>}  $tables
     */
    protected function seedMerges(array $tables): void
    {
        $merges = app(TableMergeService::class);

        $g5 = collect($tables['ground'])->firstWhere('label', 'G-5');
        $g6 = collect($tables['ground'])->firstWhere('label', 'G-6');
        $f5 = collect($tables['first'])->firstWhere('label', 'F-5');
        $f6 = collect($tables['first'])->firstWhere('label', 'F-6');

        if ($g5 && $g6 && ! $g5->merged_into_table_id) {
            $merges->merge($g6->fresh(), $g5->fresh());
        }

        if ($f5 && $f6 && ! $f5->merged_into_table_id) {
            $merges->merge($f6->fresh(), $f5->fresh());
        }
    }

    protected function seedMenu(Tenant $tenant): void
    {
        $catalog = [
            'Starters' => [
                ['name' => 'Chicken Corn Soup', 'price' => 450, 'prep' => 12, 'specialty' => false, 'starred' => false],
                ['name' => 'Dynamite Prawns', 'price' => 980, 'prep' => 15, 'specialty' => true, 'starred' => true],
                ['name' => 'Loaded Fries', 'price' => 650, 'prep' => 10, 'specialty' => false, 'starred' => false],
            ],
            'Mains' => [
                ['name' => 'Blink Smash Burger', 'price' => 1190, 'prep' => 18, 'specialty' => true, 'starred' => true],
                ['name' => 'Chicken Karahi', 'price' => 1650, 'prep' => 25, 'specialty' => false, 'starred' => false],
                ['name' => 'Beef Steak', 'price' => 2450, 'prep' => 28, 'specialty' => true, 'starred' => true],
                ['name' => 'Margherita Pizza', 'price' => 1350, 'prep' => 20, 'specialty' => false, 'starred' => false],
            ],
            'Drinks' => [
                ['name' => 'Fresh Lime', 'price' => 280, 'prep' => 5, 'specialty' => false, 'starred' => false],
                ['name' => 'Mint Margarita', 'price' => 320, 'prep' => 5, 'specialty' => false, 'starred' => false],
                ['name' => 'Soft Drink', 'price' => 180, 'prep' => 2, 'specialty' => false, 'starred' => false],
            ],
            'Desserts' => [
                ['name' => 'Molten Lava Cake', 'price' => 720, 'prep' => 14, 'specialty' => true, 'starred' => false],
                ['name' => 'Kulfi Falooda', 'price' => 480, 'prep' => 8, 'specialty' => false, 'starred' => false],
            ],
        ];

        $sortCategory = 0;
        foreach ($catalog as $categoryName => $items) {
            $category = MenuCategory::query()->updateOrCreate(
                [
                    'tenant_id' => $tenant->id,
                    'name' => $categoryName,
                ],
                [
                    'sort_order' => $sortCategory,
                    'is_active' => true,
                ]
            );

            $sortItem = 0;
            foreach ($items as $item) {
                MenuItem::query()->updateOrCreate(
                    [
                        'tenant_id' => $tenant->id,
                        'menu_category_id' => $category->id,
                        'name' => $item['name'],
                    ],
                    [
                        'description' => $item['name'].' — seeded for Blink demo service.',
                        'price' => $item['price'],
                        'discount_percent' => null,
                        'currency' => 'PKR',
                        'prep_minutes' => $item['prep'],
                        'is_available' => true,
                        'is_specialty' => $item['specialty'],
                        'is_starred' => $item['starred'],
                        'sort_order' => $sortItem,
                    ]
                );
                $sortItem++;
            }

            $sortCategory++;
        }

        $extraCheese = MenuAddon::query()->updateOrCreate(
            ['tenant_id' => $tenant->id, 'name' => 'Extra Cheese'],
            ['price' => 120, 'currency' => 'PKR', 'is_available' => true, 'sort_order' => 0]
        );
        $extraSauce = MenuAddon::query()->updateOrCreate(
            ['tenant_id' => $tenant->id, 'name' => 'Extra Sauce'],
            ['price' => 80, 'currency' => 'PKR', 'is_available' => true, 'sort_order' => 1]
        );
        $garlicBread = MenuAddon::query()->updateOrCreate(
            ['tenant_id' => $tenant->id, 'name' => 'Side Garlic Bread'],
            ['price' => 250, 'currency' => 'PKR', 'is_available' => true, 'sort_order' => 2]
        );

        $offerOn = MenuItem::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('name', ['Blink Smash Burger', 'Dynamite Prawns', 'Beef Steak', 'Margherita Pizza'])
            ->get();

        foreach ($offerOn as $item) {
            $item->addons()->syncWithoutDetaching([
                $extraCheese->id,
                $extraSauce->id,
                $garlicBread->id,
            ]);
        }

        $burger = MenuItem::query()
            ->where('tenant_id', $tenant->id)
            ->where('name', 'Blink Smash Burger')
            ->first();
        $fries = MenuItem::query()
            ->where('tenant_id', $tenant->id)
            ->where('name', 'Loaded Fries')
            ->first();
        $prawns = MenuItem::query()
            ->where('tenant_id', $tenant->id)
            ->where('name', 'Dynamite Prawns')
            ->first();
        $soup = MenuItem::query()
            ->where('tenant_id', $tenant->id)
            ->where('name', 'Chicken Corn Soup')
            ->first();

        if ($burger && $fries) {
            $combo = MenuDeal::query()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'name' => 'Smash + Fries Combo'],
                [
                    'description' => 'Blink Smash Burger with Loaded Fries — save versus ordering separately.',
                    'price' => 1650,
                    'currency' => 'PKR',
                    'is_available' => true,
                    'sort_order' => 0,
                ]
            );
            $combo->items()->sync([$burger->id, $fries->id]);
        }

        if ($prawns && $soup) {
            $starterDeal = MenuDeal::query()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'name' => 'Starters Duo'],
                [
                    'description' => 'Dynamite Prawns and Chicken Corn Soup for the table.',
                    'price' => 1280,
                    'currency' => 'PKR',
                    'is_available' => true,
                    'sort_order' => 1,
                ]
            );
            $starterDeal->items()->sync([$prawns->id, $soup->id]);
        }
    }

    /**
     * @param  array{ground: list<DiningTable>, first: list<DiningTable>}  $tables
     */
    protected function printSummary(Tenant $tenant, array $tables): void
    {
        $urls = app(TenantUrlBuilder::class);
        $restaurantUrl = $urls->restaurantQrUrl($tenant);
        $sampleTable = collect($tables['ground'])->firstWhere('label', 'G-1')
            ?? collect($tables['ground'])->first();
        $tableUrl = $sampleTable ? $urls->tableScanUrl($sampleTable) : null;
        $base = $urls->baseUrl($tenant);

        $this->command?->newLine();
        $this->command?->info('Blink demo tenant ready');
        $this->command?->line('  Tenant: '.$tenant->name.' ('.$tenant->slug.')');
        $this->command?->line('  Password for all accounts: '.self::PASSWORD);
        $this->command?->line('  Sign-in URL: '.$base.'/sign-in');
        $this->command?->line('  superadmin@blink.com  → /ops (owner)');
        $this->command?->line('  admin@blink.com       → /ops');
        $this->command?->line('  manager@blink.com     → /floor');
        $this->command?->line('  waiter@blink.com      → roster only (cannot sign in)');
        $this->command?->line('  kitchen@blink.com     → roster only (cannot sign in)');
        $this->command?->newLine();
        $this->command?->info('Customer QR / deep links');
        $this->command?->line('  Restaurant QR (join / landing): '.$restaurantUrl);
        if ($tableUrl) {
            $this->command?->line('  Sample table QR (G-1 scan):    '.$tableUrl);
        }
        $this->command?->line('  Guest menu (after scan/session): '.$base.'/menu');
        $this->command?->newLine();
    }
}
