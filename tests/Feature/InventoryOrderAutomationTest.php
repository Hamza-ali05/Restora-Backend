<?php

namespace Tests\Feature;

use App\Enums\InventoryDeductionMode;
use App\Enums\InventoryUnit;
use App\Enums\StockMovementType;
use App\Events\InventoryLow;
use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\InventoryItem;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemIngredient;
use App\Models\Order;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Inventory\OrderInventoryService;
use App\Services\Inventory\StockService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InventoryOrderAutomationTest extends TestCase
{
    use RefreshDatabase;

    public function test_preparing_deducts_recipe_once_even_on_retry(): void
    {
        [$tenant, $table, $menuItem, $ingredient] = $this->tenantWithRecipe(openingQty: 10);
        $manager = User::factory()->manager($tenant)->create();
        $kitchen = User::factory()->manager($tenant)->create();
        $order = $this->placeOrder($tenant, $table, $menuItem, quantity: 2);
        $line = $order->items()->firstOrFail();

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', ['status' => 'accepted'])
            ->assertOk();

        Sanctum::actingAs($kitchen);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', ['status' => 'preparing'])
            ->assertOk();

        // 2 servings * 0.5 = 1.0
        $this->assertEqualsWithDelta(9.0, (float) $ingredient->fresh()->current_quantity, 0.001);
        $this->assertTrue((bool) $line->fresh()->usage_logged);
        $this->assertSame(1, StockMovement::query()->where('order_item_id', $line->id)->where('type', StockMovementType::Usage)->count());

        // Retry preparing is not a valid transition; call deduct path again via service idempotency:
        TenantContext::run($tenant, function () use ($order, $ingredient) {
            app(OrderInventoryService::class)->deductOrder($order->fresh(['items', 'tenant']));
            $this->assertEqualsWithDelta(9.0, (float) $ingredient->fresh()->current_quantity, 0.001);
            $this->assertSame(1, StockMovement::query()->where('type', StockMovementType::Usage)->count());
        });
    }

    public function test_manual_only_skips_auto_but_kitchen_can_log_usage(): void
    {
        [$tenant, $table, $menuItem, $ingredient] = $this->tenantWithRecipe(
            openingQty: 10,
            mode: InventoryDeductionMode::ManualOnly,
        );
        $manager = User::factory()->manager($tenant)->create();
        $kitchen = User::factory()->manager($tenant)->create();
        $order = $this->placeOrder($tenant, $table, $menuItem);

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', ['status' => 'accepted'])
            ->assertOk();
        Sanctum::actingAs($kitchen);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', ['status' => 'preparing'])
            ->assertOk();

        $this->assertEqualsWithDelta(10.0, (float) $ingredient->fresh()->current_quantity, 0.001);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/kitchen/orders/'.$order->id.'/usage-suggestions')
            ->assertOk()
            ->assertJsonFragment(['inventory_item_id' => $ingredient->id]);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/kitchen/orders/'.$order->id.'/usage', [
                'lines' => [
                    ['inventory_item_id' => $ingredient->id, 'quantity' => 0.5],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('additional', false);

        $this->assertEqualsWithDelta(9.5, (float) $ingredient->fresh()->current_quantity, 0.001);
    }

    public function test_removal_before_preparing_with_manual_usage_creates_reversal(): void
    {
        [$tenant, $table, $menuItem, $ingredient] = $this->tenantWithRecipe(
            openingQty: 10,
            mode: InventoryDeductionMode::ManualOnly,
        );
        $manager = User::factory()->manager($tenant)->create();
        $kitchen = User::factory()->manager($tenant)->create();
        $order = $this->placeOrder($tenant, $table, $menuItem, quantity: 1);
        $line = $order->items()->firstOrFail();

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', ['status' => 'accepted'])
            ->assertOk();

        TenantContext::run($tenant, function () use ($order, $line, $ingredient, $kitchen) {
            app(StockService::class)->adjust($ingredient->fresh(), -0.5, StockMovementType::Usage, [
                'order_id' => $order->id,
                'order_item_id' => $line->id,
                'user_id' => $kitchen->id,
                'idempotency_key' => "order_item:{$line->id}:usage:{$ingredient->id}",
                'note' => 'Pre-prep usage',
            ]);
            $line->forceFill(['usage_logged' => true])->save();
        });

        $qtyBeforeRemove = (float) $ingredient->fresh()->current_quantity;

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/orders/'.$order->id.'/items/'.$line->id.'/remove', [
                'reason' => 'Guest cancelled',
            ])
            ->assertOk();

        // order_item_id is nullified on line delete (FK nullOnDelete); assert via order + type.
        $this->assertTrue(
            StockMovement::query()
                ->where('order_id', $order->id)
                ->where('type', StockMovementType::Reversal)
                ->exists()
        );
        $this->assertGreaterThan($qtyBeforeRemove, (float) $ingredient->fresh()->current_quantity);
    }

    public function test_removal_before_preparing_without_usage_is_noop(): void
    {
        [$tenant, $table, $menuItem, $ingredient] = $this->tenantWithRecipe(openingQty: 10);
        $manager = User::factory()->manager($tenant)->create();
        $order = $this->placeOrder($tenant, $table, $menuItem);
        $line = $order->items()->firstOrFail();

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', ['status' => 'accepted'])
            ->assertOk();

        $before = (float) $ingredient->fresh()->current_quantity;

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/orders/'.$order->id.'/items/'.$line->id.'/remove', [
                'reason' => 'Changed mind',
            ])
            ->assertOk();

        $this->assertEqualsWithDelta($before, (float) $ingredient->fresh()->current_quantity, 0.001);
        $this->assertSame(0, StockMovement::query()->whereIn('type', [StockMovementType::Reversal, StockMovementType::Waste])->count());
    }

    public function test_removal_while_preparing_creates_waste(): void
    {
        [$tenant, $table, $menuItem, $ingredient] = $this->tenantWithRecipe(openingQty: 10);
        $manager = User::factory()->manager($tenant)->create();
        $kitchen = User::factory()->manager($tenant)->create();
        $order = $this->placeOrder($tenant, $table, $menuItem, quantity: 2);
        $line = $order->items()->firstOrFail();

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', ['status' => 'accepted'])
            ->assertOk();
        Sanctum::actingAs($kitchen);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', ['status' => 'preparing'])
            ->assertOk();

        $afterPrep = (float) $ingredient->fresh()->current_quantity; // 9.0

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/orders/'.$order->id.'/items/'.$line->id.'/remove', [
                'reason' => 'Waste',
                'quantity' => 1,
                'acknowledge_waste' => true,
            ])
            ->assertOk();

        $this->assertTrue(
            StockMovement::query()->where('type', StockMovementType::Waste)->where('order_item_id', $line->id)->exists()
        );
        // Net stock unchanged vs post-prep (reclass restore+waste).
        $this->assertEqualsWithDelta($afterPrep, (float) $ingredient->fresh()->current_quantity, 0.001);
    }

    public function test_cancel_after_preparing_wastes_usage(): void
    {
        [$tenant, $table, $menuItem, $ingredient] = $this->tenantWithRecipe(openingQty: 10);
        $manager = User::factory()->manager($tenant)->create();
        $kitchen = User::factory()->manager($tenant)->create();
        $order = $this->placeOrder($tenant, $table, $menuItem);

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', ['status' => 'accepted'])
            ->assertOk();
        Sanctum::actingAs($kitchen);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', ['status' => 'preparing'])
            ->assertOk();

        $afterPrep = (float) $ingredient->fresh()->current_quantity;

        // Manager cannot cancel from preparing via floor matrix  use kitchen... actually only pending?cancelled for manager.
        // Cancel empty via full remove with waste ack.
        $line = $order->items()->firstOrFail();
        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/orders/'.$order->id.'/items/'.$line->id.'/remove', [
                'reason' => 'Cancel all',
                'acknowledge_waste' => true,
            ])
            ->assertOk()
            ->assertJsonPath('order.status', 'cancelled');

        $this->assertTrue(StockMovement::query()->where('type', StockMovementType::Waste)->exists());
        $this->assertEqualsWithDelta($afterPrep, (float) $ingredient->fresh()->current_quantity, 0.001);
    }

    public function test_cancel_after_accepted_without_usage_no_stock_change(): void
    {
        [$tenant, $table, $menuItem, $ingredient] = $this->tenantWithRecipe(openingQty: 10);
        $manager = User::factory()->manager($tenant)->create();
        $order = $this->placeOrder($tenant, $table, $menuItem);
        $line = $order->items()->firstOrFail();

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', ['status' => 'accepted'])
            ->assertOk();

        $before = (float) $ingredient->fresh()->current_quantity;

        // Managers cannot transition accepted?cancelled; empty the order instead.
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/orders/'.$order->id.'/items/'.$line->id.'/remove', [
                'reason' => 'Unapprove by emptying',
            ])
            ->assertOk()
            ->assertJsonPath('order.status', 'cancelled');

        $this->assertEqualsWithDelta($before, (float) $ingredient->fresh()->current_quantity, 0.001);
        $this->assertSame(0, StockMovement::query()->whereIn('type', [
            StockMovementType::Usage,
            StockMovementType::Reversal,
            StockMovementType::Waste,
        ])->count());
    }

    public function test_low_stock_event_fires_once_per_crossing(): void
    {
        Event::fake([InventoryLow::class]);

        [$tenant, $table, $menuItem, $ingredient] = $this->tenantWithRecipe(
            openingQty: 1.0,
            reorder: 0.8,
            perServing: 0.5,
        );
        $manager = User::factory()->manager($tenant)->create();
        $kitchen = User::factory()->manager($tenant)->create();

        // First order: 1 serving ? 0.5 left (crosses 0.8)
        $order1 = $this->placeOrder($tenant, $table, $menuItem, quantity: 1);
        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order1->id.'/transition', ['status' => 'accepted'])
            ->assertOk();
        Sanctum::actingAs($kitchen);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order1->id.'/transition', ['status' => 'preparing'])
            ->assertOk();

        Event::assertDispatchedTimes(InventoryLow::class, 1);

        // Second order while already below reorder ? no new event
        $order2 = $this->placeOrder($tenant, $table, $menuItem, quantity: 1, paymentMethod: 'pay_at_table');
        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order2->id.'/transition', ['status' => 'accepted'])
            ->assertOk();
        Sanctum::actingAs($kitchen);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order2->id.'/transition', ['status' => 'preparing'])
            ->assertOk();

        Event::assertDispatchedTimes(InventoryLow::class, 1);
    }

    public function test_auto_disable_and_reenable_menu_item(): void
    {
        [$tenant, $table, $menuItem, $ingredient] = $this->tenantWithRecipe(
            openingQty: 0.5,
            perServing: 0.5,
            autoDisable: true,
        );
        $manager = User::factory()->manager($tenant)->create();
        $kitchen = User::factory()->manager($tenant)->create();
        $order = $this->placeOrder($tenant, $table, $menuItem);

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', ['status' => 'accepted'])
            ->assertOk();
        Sanctum::actingAs($kitchen);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', ['status' => 'preparing'])
            ->assertOk();

        $this->assertFalse((bool) $menuItem->fresh()->is_available);

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/inventory/'.$ingredient->id.'/purchase', [
                'quantity' => 5,
                'unit_cost' => 10,
            ])
            ->assertOk();

        $this->assertTrue((bool) $menuItem->fresh()->is_available);
    }

    public function test_shared_ingredient_concurrency_across_orders(): void
    {
        [$tenant, $table, $menuItem, $ingredient] = $this->tenantWithRecipe(openingQty: 20, perServing: 1);
        $manager = User::factory()->manager($tenant)->create();
        $kitchen = User::factory()->manager($tenant)->create();

        $orders = [];
        for ($i = 0; $i < 5; $i++) {
            $orders[] = $this->placeOrder($tenant, $table, $menuItem, paymentMethod: 'pay_at_table');
        }

        Sanctum::actingAs($manager);
        foreach ($orders as $order) {
            $this->withHeaders($this->tenantHeaders($tenant))
                ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', ['status' => 'accepted'])
                ->assertOk();
        }

        Sanctum::actingAs($kitchen);
        foreach ($orders as $order) {
            $this->withHeaders($this->tenantHeaders($tenant))
                ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', ['status' => 'preparing'])
                ->assertOk();
        }

        $this->assertEqualsWithDelta(15.0, (float) $ingredient->fresh()->current_quantity, 0.001);
        $this->assertSame(5, StockMovement::query()->where('type', StockMovementType::Usage)->count());
    }

    public function test_cross_tenant_inventory_isolation(): void
    {
        [$tenantA, $tableA, $menuA, $ingredientA] = $this->tenantWithRecipe(slug: 'alpha', openingQty: 10);
        [$tenantB, , , $ingredientB] = $this->tenantWithRecipe(slug: 'beta', openingQty: 10);
        $managerA = User::factory()->manager($tenantA)->create();

        Sanctum::actingAs($managerA);
        $this->withHeaders($this->tenantHeaders($tenantA))
            ->getJson('/api/tenant/inventory/usage-report')
            ->assertOk()
            ->assertJsonMissing(['inventory_item_id' => $ingredientB->id]);

        $this->withHeaders($this->tenantHeaders($tenantA))
            ->getJson('/api/tenant/inventory/'.$ingredientB->id.'/movements')
            ->assertNotFound();
    }

    public function test_manual_usage_after_auto_marks_additional(): void
    {
        [$tenant, $table, $menuItem, $ingredient] = $this->tenantWithRecipe(openingQty: 10);
        $manager = User::factory()->manager($tenant)->create();
        $kitchen = User::factory()->manager($tenant)->create();
        $order = $this->placeOrder($tenant, $table, $menuItem);

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', ['status' => 'accepted'])
            ->assertOk();
        Sanctum::actingAs($kitchen);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', ['status' => 'preparing'])
            ->assertOk();

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/kitchen/orders/'.$order->id.'/usage', [
                'lines' => [['inventory_item_id' => $ingredient->id, 'quantity' => 0.25]],
            ])
            ->assertOk()
            ->assertJsonPath('additional', true);
    }

    /**
     * @return array{0: Tenant, 1: DiningTable, 2: MenuItem, 3: InventoryItem}
     */
    protected function tenantWithRecipe(
        string $slug = 'inv-auto',
        float $openingQty = 10,
        float $reorder = 2,
        float $perServing = 0.5,
        InventoryDeductionMode $mode = InventoryDeductionMode::OnPreparing,
        bool $autoDisable = false,
    ): array {
        $tenant = Tenant::factory()->create([
            'slug' => $slug,
            'is_active' => true,
            'restaurant_qr_token' => (string) Str::uuid(),
            'inventory_deduction_mode' => $mode,
            'auto_disable_menu_items' => $autoDisable,
            'allow_negative_stock' => false,
        ]);

        $floor = Floor::factory()->create(['tenant_id' => $tenant->id]);
        $table = DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
            'capacity' => 8,
            'qr_token' => (string) Str::uuid(),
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
            'name' => 'Test Dish',
            'price' => 500,
            'currency' => 'PKR',
            'prep_minutes' => 15,
            'is_available' => true,
            'sort_order' => 0,
        ]);

        $ingredient = null;
        TenantContext::run($tenant, function () use ($tenant, $menuItem, $openingQty, $reorder, $perServing, &$ingredient) {
            $ingredient = InventoryItem::factory()->create([
                'tenant_id' => $tenant->id,
                'name' => 'Chicken',
                'sku' => 'CHK-'.$tenant->slug,
                'unit' => InventoryUnit::Kilogram,
                'current_quantity' => 0,
                'reorder_level' => $reorder,
                'cost_per_unit' => 100,
            ]);
            app(StockService::class)->adjust($ingredient, $openingQty, StockMovementType::Opening, [
                'note' => 'Test opening',
            ]);
            MenuItemIngredient::query()->create([
                'tenant_id' => $tenant->id,
                'menu_item_id' => $menuItem->id,
                'inventory_item_id' => $ingredient->id,
                'quantity_per_serving' => $perServing,
                'is_optional' => false,
            ]);
        });

        return [$tenant, $table, $menuItem, $ingredient->fresh()];
    }

    protected function placeOrder(
        Tenant $tenant,
        DiningTable $table,
        MenuItem $item,
        string $paymentMethod = 'pay_at_table',
        int $quantity = 1,
    ): Order {
        $scan = $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/public/tables/'.$table->qr_token)
            ->assertOk();
        $guestToken = $scan->json('session.guest_token');

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/public/tables/'.$table->qr_token.'/party-size', [
                'guest_token' => $guestToken,
                'party_size' => 2,
            ])
            ->assertOk();

        $orderId = $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/public/orders', [
                'guest_token' => $guestToken,
                'payment_method' => $paymentMethod,
                'items' => [
                    ['menu_item_id' => $item->id, 'quantity' => $quantity],
                ],
            ])
            ->assertCreated()
            ->json('order.id');

        return Order::query()->with(['items', 'payment'])->findOrFail($orderId);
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
