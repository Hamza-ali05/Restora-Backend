<?php

namespace Tests\Feature;

use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RouteGroupSmokeTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_and_role_route_groups_respond_as_expected(): void
    {
        [$tenant, $table, $item] = $this->tenantWithMenu();
        $headers = $this->tenantHeaders($tenant);

        $this->withHeaders($headers)
            ->getJson('/api/public/restaurant/'.$tenant->restaurant_qr_token)
            ->assertOk();

        $this->withHeaders($headers)
            ->getJson('/api/public/menu')
            ->assertOk()
            ->assertJsonStructure(['starred', 'categories', 'tax_rate_percent']);

        $this->withHeaders($headers)
            ->getJson('/api/public/tables/'.$table->qr_token)
            ->assertOk();

        $super = User::factory()->superAdmin($tenant)->create();
        $admin = User::factory()->admin($tenant)->create();
        $manager = User::factory()->manager($tenant)->create();
        $platform = User::factory()->platformSuperAdmin()->create();

        Sanctum::actingAs($super);
        $this->withHeaders($headers)->getJson('/api/tenant/dashboard')->assertOk();
        $this->withHeaders($headers)->getJson('/api/tenant/orders')->assertOk();

        Sanctum::actingAs($admin);
        $this->withHeaders($headers)->getJson('/api/tenant/staff')->assertOk();

        Sanctum::actingAs($manager);
        $this->withHeaders($headers)->getJson('/api/tenant/queue')->assertOk();
        $this->withHeaders($headers)->getJson('/api/tenant/floor/orders')->assertOk();
        $this->withHeaders($headers)->getJson('/api/tenant/inventory/summary')->assertOk();
        $this->withHeaders($headers)->getJson('/api/tenant/notifications')->assertOk();

        Sanctum::actingAs($platform);
        $this->getJson('/api/platform/dashboard')->assertOk();
        $this->getJson('/api/platform/tenants')->assertOk();

        // Platform user cannot use tenant ops APIs.
        $this->withHeaders($headers)->getJson('/api/tenant/dashboard')->assertForbidden();

        unset($item, $admin);
    }

    /**
     * @return array{0: Tenant, 1: DiningTable, 2: MenuItem}
     */
    protected function tenantWithMenu(string $slug = 'smoke'): array
    {
        $tenant = Tenant::factory()->create([
            'slug' => $slug,
            'is_active' => true,
            'restaurant_qr_token' => (string) Str::uuid(),
        ]);
        $floor = Floor::factory()->create(['tenant_id' => $tenant->id]);
        $table = DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
            'capacity' => 4,
            'qr_token' => (string) Str::uuid(),
        ]);
        $category = MenuCategory::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Mains',
            'sort_order' => 1,
            'is_active' => true,
        ]);
        $item = MenuItem::query()->create([
            'tenant_id' => $tenant->id,
            'menu_category_id' => $category->id,
            'name' => 'Burger',
            'price' => 500,
            'currency' => 'PKR',
            'prep_minutes' => 15,
            'is_available' => true,
            'sort_order' => 1,
        ]);

        return [$tenant, $table, $item];
    }

    /**
     * @return array<string, string>
     */
    protected function tenantHeaders(Tenant $tenant): array
    {
        return [
            'X-Tenant-Slug' => $tenant->slug,
            'Origin' => 'http://'.$tenant->slug.'.localhost:5173',
            'Referer' => 'http://'.$tenant->slug.'.localhost:5173/',
        ];
    }
}
