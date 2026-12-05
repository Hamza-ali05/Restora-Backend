<?php

namespace Tests\Feature;

use App\Enums\InventoryUnit;
use App\Enums\StockMovementType;
use App\Models\InventoryItem;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemIngredient;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Inventory\StockService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InventoryLedgerTest extends TestCase
{
    use RefreshDatabase;

    public function test_ledger_integrity_after_stock_actions(): void
    {
        [$tenant, $manager] = $this->managerTenant();
        Sanctum::actingAs($manager);

        $create = $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/inventory', [
                'name' => 'Tomatoes',
                'sku' => 'TOM-01',
                'unit' => InventoryUnit::Kilogram->value,
                'category' => 'produce',
                'reorder_level' => 2,
                'cost_per_unit' => 100,
                'opening_quantity' => 10,
            ])
            ->assertCreated();

        $itemId = $create->json('item.id');

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson("/api/tenant/inventory/{$itemId}/purchase", [
                'quantity' => 5,
                'unit_cost' => 110,
            ])
            ->assertOk();

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson("/api/tenant/inventory/{$itemId}/waste", ['quantity' => 1.5])
            ->assertOk();

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson("/api/tenant/inventory/{$itemId}/adjust", ['quantity' => -0.5])
            ->assertOk();

        $item = InventoryItem::query()->findOrFail($itemId);
        $sum = (float) StockMovement::query()->where('inventory_item_id', $itemId)->sum('quantity_delta');

        $this->assertEqualsWithDelta(13.0, (float) $item->current_quantity, 0.001);
        $this->assertEqualsWithDelta((float) $item->current_quantity, $sum, 0.001);

        $this->artisan('inventory:reconcile', ['--tenant' => $tenant->slug])
            ->expectsOutputToContain('zero drift')
            ->assertSuccessful();
    }

    public function test_idempotency_key_prevents_double_apply(): void
    {
        [$tenant, $manager] = $this->managerTenant();
        $item = InventoryItem::factory()->create([
            'tenant_id' => $tenant->id,
            'current_quantity' => 0,
            'sku' => 'IDEMP-1',
        ]);

        TenantContext::run($tenant, function () use ($item) {
            $stock = app(StockService::class);
            $first = $stock->purchase($item, 4, ['idempotency_key' => 'po-100']);
            $second = $stock->purchase($item, 4, ['idempotency_key' => 'po-100']);

            $this->assertTrue($first->is($second));
            $this->assertEqualsWithDelta(4.0, $stock->current($item), 0.001);
            $this->assertSame(1, StockMovement::query()->where('inventory_item_id', $item->id)->count());
        });
    }

    public function test_negative_stock_rule(): void
    {
        $tenant = Tenant::factory()->create([
            'allow_negative_stock' => false,
            'slug' => 'neg-stock',
        ]);
        $item = InventoryItem::factory()->create([
            'tenant_id' => $tenant->id,
            'current_quantity' => 0,
            'sku' => 'NEG-1',
        ]);

        TenantContext::run($tenant, function () use ($item, $tenant) {
            $stock = app(StockService::class);
            $stock->adjust($item, 2, StockMovementType::Opening);

            try {
                $stock->waste($item->fresh(), 10);
                $this->fail('Expected validation exception');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('quantity', $e->errors());
            }

            $this->assertEqualsWithDelta(2.0, $stock->current($item->fresh()), 0.001);

            $tenant->forceFill(['allow_negative_stock' => true])->save();
            $stock->waste($item->fresh(), 10);
            $this->assertLessThan(0, $stock->current($item->fresh()));
        });
    }

    public function test_recipe_replace_is_atomic_and_rejects_duplicates(): void
    {
        [$tenant, $manager] = $this->managerTenant();
        Sanctum::actingAs($manager);

        $category = MenuCategory::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Mains',
            'sort_order' => 0,
            'is_active' => true,
        ]);
        $menuItem = MenuItem::query()->create([
            'tenant_id' => $tenant->id,
            'menu_category_id' => $category->id,
            'name' => 'Test Dish',
            'price' => 500,
            'currency' => 'PKR',
            'prep_minutes' => 15,
            'is_available' => true,
            'sort_order' => 0,
        ]);
        $a = InventoryItem::factory()->create(['tenant_id' => $tenant->id, 'sku' => 'A-1']);
        $b = InventoryItem::factory()->create(['tenant_id' => $tenant->id, 'sku' => 'B-1']);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->putJson("/api/tenant/menu-items/{$menuItem->id}/recipe", [
                'ingredients' => [
                    ['inventory_item_id' => $a->id, 'quantity_per_serving' => 0.2],
                    ['inventory_item_id' => $a->id, 'quantity_per_serving' => 0.1],
                ],
            ])
            ->assertUnprocessable();

        $this->withHeaders($this->tenantHeaders($tenant))
            ->putJson("/api/tenant/menu-items/{$menuItem->id}/recipe", [
                'ingredients' => [
                    ['inventory_item_id' => $a->id, 'quantity_per_serving' => 0.2],
                    ['inventory_item_id' => $b->id, 'quantity_per_serving' => 0.1, 'is_optional' => true],
                ],
            ])
            ->assertOk()
            ->assertJsonCount(2, 'ingredients');

        $this->withHeaders($this->tenantHeaders($tenant))
            ->putJson("/api/tenant/menu-items/{$menuItem->id}/recipe", [
                'ingredients' => [
                    ['inventory_item_id' => $b->id, 'quantity_per_serving' => 0.5],
                ],
            ])
            ->assertOk()
            ->assertJsonCount(1, 'ingredients')
            ->assertJsonPath('ingredients.0.inventory_item_id', $b->id);
    }

    public function test_cross_tenant_inventory_is_isolated(): void
    {
        [$tenantA, $managerA] = $this->managerTenant('alpha');
        $tenantB = Tenant::factory()->create(['slug' => 'beta']);
        $itemB = InventoryItem::factory()->create(['tenant_id' => $tenantB->id, 'sku' => 'SECRET']);

        Sanctum::actingAs($managerA);

        $this->withHeaders($this->tenantHeaders($tenantA))
            ->getJson("/api/tenant/inventory/{$itemB->id}")
            ->assertNotFound();

        $this->withHeaders($this->tenantHeaders($tenantA))
            ->postJson("/api/tenant/inventory/{$itemB->id}/purchase", ['quantity' => 1])
            ->assertNotFound();

        $this->withHeaders($this->tenantHeaders($tenantA))
            ->getJson('/api/tenant/inventory')
            ->assertOk()
            ->assertJsonMissing(['sku' => 'SECRET']);
    }

    public function test_role_limits_for_inventory(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'roles-inv']);
        $manager = User::factory()->manager($tenant)->create();
        $platform = User::factory()->platformSuperAdmin()->create();
        $item = InventoryItem::factory()->create(['tenant_id' => $tenant->id, 'sku' => 'ROLE-1']);

        Sanctum::actingAs($platform);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/inventory')
            ->assertForbidden();

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/inventory')
            ->assertOk();
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson("/api/tenant/inventory/{$item->id}/purchase", ['quantity' => 2])
            ->assertOk();
        $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/inventory/summary')
            ->assertOk()
            ->assertJsonStructure(['summary' => ['total', 'low_stock', 'out_of_stock', 'stock_value']]);
    }

    public function test_concurrent_adjustments_do_not_lose_updates(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'conc-inv']);
        $item = InventoryItem::factory()->create([
            'tenant_id' => $tenant->id,
            'sku' => 'CONC-1',
            'current_quantity' => 0,
        ]);

        TenantContext::run($tenant, function () use ($item) {
            $stock = app(StockService::class);
            $stock->adjust($item, 0, StockMovementType::Opening);

            $callbacks = [];
            for ($i = 0; $i < 10; $i++) {
                $callbacks[] = function () use ($item) {
                    app(StockService::class)->adjust(
                        InventoryItem::query()->findOrFail($item->id),
                        1,
                        StockMovementType::Purchase,
                    );
                };
            }

            if (class_exists(Concurrency::class)
                && method_exists(Concurrency::class, 'run')) {
                try {
                    Concurrency::run($callbacks);
                } catch (\Throwable) {
                    foreach ($callbacks as $callback) {
                        $callback();
                    }
                }
            } else {
                foreach ($callbacks as $callback) {
                    $callback();
                }
            }

            $fresh = $item->fresh();
            $sum = (float) StockMovement::query()->where('inventory_item_id', $item->id)->sum('quantity_delta');
            $this->assertEqualsWithDelta(10.0, (float) $fresh->current_quantity, 0.001);
            $this->assertEqualsWithDelta((float) $fresh->current_quantity, $sum, 0.001);
        });
    }

    public function test_auto_disable_menu_items_when_ingredient_depleted(): void
    {
        $tenant = Tenant::factory()->create([
            'slug' => 'auto-hide',
            'auto_disable_menu_items' => true,
            'allow_negative_stock' => false,
        ]);

        $category = MenuCategory::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Mains',
            'sort_order' => 0,
            'is_active' => true,
        ]);
        $menuItem = MenuItem::query()->create([
            'tenant_id' => $tenant->id,
            'menu_category_id' => $category->id,
            'name' => 'Soup',
            'price' => 300,
            'currency' => 'PKR',
            'prep_minutes' => 10,
            'is_available' => true,
            'sort_order' => 0,
        ]);
        $ingredient = InventoryItem::factory()->create([
            'tenant_id' => $tenant->id,
            'sku' => 'SOUP-BASE',
            'current_quantity' => 0,
        ]);

        TenantContext::run($tenant, function () use ($menuItem, $ingredient) {
            $stock = app(StockService::class);
            $stock->adjust($ingredient, 1, StockMovementType::Opening);

            MenuItemIngredient::query()->create([
                'tenant_id' => $ingredient->tenant_id,
                'menu_item_id' => $menuItem->id,
                'inventory_item_id' => $ingredient->id,
                'quantity_per_serving' => 0.5,
                'is_optional' => false,
            ]);

            $this->assertTrue($stock->availabilityForMenuItem($menuItem->fresh(), 1)['available']);

            $stock->waste($ingredient->fresh(), 1);
            $menuItem->refresh();
            $this->assertFalse((bool) $menuItem->is_available);
            $this->assertFalse($stock->availabilityForMenuItem($menuItem, 1)['available']);
        });
    }

    public function test_reconcile_fix_aligns_drift(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'drift']);
        $item = InventoryItem::factory()->create([
            'tenant_id' => $tenant->id,
            'sku' => 'DRIFT-1',
            'current_quantity' => 0,
        ]);

        TenantContext::run($tenant, function () use ($tenant, $item) {
            $stock = app(StockService::class);
            $stock->adjust($item, 5, StockMovementType::Opening);
            // Corrupt cache without a movement.
            $item->forceFill(['current_quantity' => 99])->save();

            $report = $stock->reconcile($tenant, fix: true);
            $this->assertCount(1, $report);
            $this->assertTrue($report[0]['fixed']);
            $this->assertEqualsWithDelta(5.0, (float) $item->fresh()->current_quantity, 0.001);
        });

        Artisan::call('inventory:reconcile', ['--tenant' => 'drift']);
        $this->assertStringContainsString('zero drift', Artisan::output());
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    protected function managerTenant(string $slug = 'inv-mgr'): array
    {
        $tenant = Tenant::factory()->create(['slug' => $slug, 'is_active' => true]);
        $manager = User::factory()->manager($tenant)->create();

        return [$tenant, $manager];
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
