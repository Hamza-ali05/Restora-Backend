<?php

namespace Tests\Feature;

use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\TableSession;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TableSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CrossTenantIsolationSuiteTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Collection GETs and meta routes that do not bind foreign tenant IDs.
     *
     * @var list<string>
     */
    protected array $allowlistExact = [
        'api/tenant/dashboard',
        'api/tenant/activity',
        'api/tenant/activity/summary',
        'api/tenant/activity/export.csv',
        'api/tenant/menu',
        'api/tenant/orders',
        'api/tenant/queue',
        'api/tenant/seating/forecast',
        'api/tenant/floors',
        'api/tenant/tables',
        'api/tenant/staff',
        'api/tenant/complaints',
        'api/tenant/inventory',
        'api/tenant/inventory/summary',
        'api/tenant/inventory/usage-report',
        'api/tenant/floor/orders',
        'api/tenant/notifications',
        'api/tenant/notifications/unread-count',
        'api/tenant/notifications/read-all',
        'api/tenant/qr/tables.pdf',
        'api/tenant/qr/restaurant',
        'api/tenant/qr/restaurant.svg',
        'api/tenant/qr/restaurant.pdf',
        'api/tenant/qr/restaurant/regenerate',
        'api/tenant/menu/categories',
        'api/tenant/menu/items',
        'api/tenant/tables/bulk',
    ];

    public function test_tenant_a_cannot_read_or_write_tenant_b_resources_via_id_guessing(): void
    {
        $a = $this->seedTenant('iso-a');
        $b = $this->seedTenant('iso-b');

        $managerA = User::factory()->manager($a['tenant'])->create();
        Sanctum::actingAs($managerA);

        $paramMap = [
            'activityLog' => (string) Str::uuid(),
            'menuCategory' => $b['category']->id,
            'menuItem' => $b['item']->id,
            'order' => $b['order']->id,
            'entry' => (string) Str::uuid(),
            'floor' => $b['floor']->id,
            'diningTable' => $b['table']->id,
            'staff' => User::factory()->admin($b['tenant'])->create()->id,
            'item' => $b['order']->items()->firstOrFail()->id,
            'complaint' => (string) Str::uuid(),
            'inventoryItem' => (string) Str::uuid(),
            'notification' => (string) Str::uuid(),
            'tableSession' => $b['session']->id,
        ];

        $probed = 0;
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'api/tenant')) {
                continue;
            }
            if (in_array($uri, $this->allowlistExact, true)) {
                continue;
            }
            if (! str_contains($uri, '{')) {
                continue;
            }

            $methods = array_values(array_filter(
                $route->methods(),
                fn (string $m) => ! in_array($m, ['HEAD', 'OPTIONS'], true)
            ));
            if ($methods === []) {
                continue;
            }

            $path = '/'.$uri;
            foreach ($paramMap as $name => $value) {
                $path = str_replace('{'.$name.'}', $value, $path);
            }
            if (str_contains($path, '{')) {
                // Unresolved parameters — skip exotic routes.
                continue;
            }

            $method = strtolower($methods[0]);
            $response = $this
                ->withHeaders($this->tenantHeaders($a['tenant']))
                ->json($method, $path, $this->harmlessBody($uri));

            $this->assertContains(
                $response->status(),
                [403, 404, 405, 422],
                "Tenant A accessed B resource via {$method} {$path} → {$response->status()}"
            );
            $probed++;
        }

        $this->assertGreaterThan(10, $probed, 'Expected to probe parameterized tenant routes');
    }

    public function test_header_slug_swap_and_token_reuse_are_rejected(): void
    {
        $a = $this->seedTenant('swap-a');
        $b = $this->seedTenant('swap-b');
        $userA = User::factory()->superAdmin($a['tenant'])->create();

        Sanctum::actingAs($userA);

        // A's session + B's slug.
        $this->withHeaders($this->tenantHeaders($b['tenant']))
            ->getJson('/api/tenant/dashboard')
            ->assertForbidden();

        $this->withHeaders($this->tenantHeaders($b['tenant']))
            ->getJson('/api/tenant/orders/'.$b['order']->id)
            ->assertForbidden();

        // A's slug but B's order id.
        $this->withHeaders($this->tenantHeaders($a['tenant']))
            ->getJson('/api/tenant/orders/'.$b['order']->id)
            ->assertNotFound();

        $this->withHeaders($this->tenantHeaders($a['tenant']))
            ->getJson('/api/tenant/tables/'.$b['table']->id.'/qr.svg')
            ->assertNotFound();

        $this->withHeaders($this->tenantHeaders($a['tenant']))
            ->postJson('/api/tenant/table-sessions/'.$b['session']->id.'/close')
            ->assertNotFound();

        // Public scan of B's table with A's tenant header must not leak B session under A.
        $this->withHeaders($this->tenantHeaders($a['tenant']))
            ->getJson('/api/public/tables/'.$b['table']->qr_token)
            ->assertNotFound();
    }

    /**
     * @return array{
     *   tenant: Tenant,
     *   floor: Floor,
     *   table: DiningTable,
     *   category: MenuCategory,
     *   item: MenuItem,
     *   order: Order,
     *   session: TableSession
     * }
     */
    protected function seedTenant(string $slug): array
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

        $headers = $this->tenantHeaders($tenant);
        $scan = $this->withHeaders($headers)
            ->getJson('/api/public/tables/'.$table->qr_token)
            ->assertOk();
        $guestToken = $scan->json('session.guest_token');
        $this->withHeaders($headers)
            ->postJson('/api/public/tables/'.$table->qr_token.'/party-size', [
                'guest_token' => $guestToken,
                'party_size' => 2,
            ])
            ->assertOk();
        $orderId = $this->withHeaders($headers)
            ->postJson('/api/public/orders', [
                'guest_token' => $guestToken,
                'payment_method' => 'pay_at_table',
                'items' => [['menu_item_id' => $item->id, 'quantity' => 1]],
            ])
            ->assertCreated()
            ->json('order.id');

        $order = Order::query()->with('items')->findOrFail($orderId);
        $session = app(TableSessionService::class)->openOrReuse($table->fresh());

        return compact('tenant', 'floor', 'table', 'category', 'item', 'order', 'session');
    }

    /**
     * @return array<string, mixed>
     */
    protected function harmlessBody(string $uri): array
    {
        if (str_contains($uri, 'status')) {
            return ['status' => 'available'];
        }
        if (str_contains($uri, 'assign')) {
            return ['table_id' => (string) Str::uuid()];
        }
        if (str_contains($uri, 'transition')) {
            return ['status' => 'accepted'];
        }
        if (str_contains($uri, 'remove')) {
            return ['reason' => 'cross-tenant probe'];
        }
        if (str_contains($uri, 'resolve')) {
            return ['resolution_note' => 'probe', 'action' => 'none'];
        }
        if (str_contains($uri, 'close')) {
            return ['close_reason' => 'manager_closed'];
        }

        return [];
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
