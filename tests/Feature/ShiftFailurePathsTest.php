<?php

namespace Tests\Feature;

use App\Enums\InventoryDeductionMode;
use App\Enums\InventoryUnit;
use App\Enums\NotificationType;
use App\Enums\StockMovementType;
use App\Models\AppNotification;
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
use App\Services\Inventory\StockService;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ShiftFailurePathsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_unapprove_requires_reason(): void
    {
        [$tenant, $table, $item] = $this->tenantWithMenu();
        $manager = User::factory()->manager($tenant)->create();
        $order = $this->placeOrder($tenant, $table, $item);

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', [
                'status' => 'cancelled',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rejection_reason_code']);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', [
                'status' => 'cancelled',
                'rejection_reason_code' => 'out_of_stock',
                'password' => 'password',
                'rejection_note' => 'Kitchen overloaded',
            ])
            ->assertOk()
            ->assertJsonPath('order.status', 'cancelled')
            ->assertJsonPath('order.status_label', 'Unapproved')
            ->assertJsonPath('order.rejection_reason_code', 'out_of_stock');
    }

    public function test_item_removal_reversal_and_waste(): void
    {
        [$tenant, $table, $menuItem, $ingredient] = $this->tenantWithRecipe(
            openingQty: 10,
            mode: InventoryDeductionMode::OnPreparing,
        );
        $manager = User::factory()->manager($tenant)->create();
        $kitchen = User::factory()->manager($tenant)->create();

        // Reversal path: preparing logs usage, then remove with waste ack after preparing.
        $orderWaste = $this->placeOrder($tenant, $table, $menuItem, quantity: 1);
        $lineWaste = $orderWaste->items()->firstOrFail();

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$orderWaste->id.'/transition', ['status' => 'accepted'])
            ->assertOk();
        Sanctum::actingAs($kitchen);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$orderWaste->id.'/transition', ['status' => 'preparing'])
            ->assertOk();
        $this->assertEqualsWithDelta(9.5, (float) $ingredient->fresh()->current_quantity, 0.001);

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/orders/'.$orderWaste->id.'/items/'.$lineWaste->id.'/remove', [
                'reason' => 'Burned',
                'acknowledge_waste' => true,
            ])
            ->assertOk();

        $this->assertTrue(
            StockMovement::query()
                ->where('order_id', $orderWaste->id)
                ->where('type', StockMovementType::Waste)
                ->exists()
        );

        // Reversal path: manual usage before preparing, then remove without waste.
        [$tenant2, $table2, $menuItem2, $ingredient2] = $this->tenantWithRecipe(
            slug: 'shift-rev',
            openingQty: 10,
            mode: InventoryDeductionMode::ManualOnly,
        );
        $manager2 = User::factory()->manager($tenant2)->create();
        $kitchen2 = User::factory()->manager($tenant2)->create();
        $orderRev = $this->placeOrder($tenant2, $table2, $menuItem2, quantity: 1);
        $lineRev = $orderRev->items()->firstOrFail();

        Sanctum::actingAs($manager2);
        $this->withHeaders($this->tenantHeaders($tenant2))
            ->postJson('/api/tenant/floor/orders/'.$orderRev->id.'/transition', ['status' => 'accepted'])
            ->assertOk();

        TenantContext::run($tenant2, function () use ($orderRev, $lineRev, $ingredient2, $kitchen2) {
            app(StockService::class)->adjust($ingredient2->fresh(), -0.5, StockMovementType::Usage, [
                'order_id' => $orderRev->id,
                'order_item_id' => $lineRev->id,
                'user_id' => $kitchen2->id,
                'idempotency_key' => "order_item:{$lineRev->id}:usage:{$ingredient2->id}",
                'note' => 'Pre-prep usage',
            ]);
            $lineRev->forceFill(['usage_logged' => true])->save();
        });

        $qtyBefore = (float) $ingredient2->fresh()->current_quantity;
        Sanctum::actingAs($manager2);
        $this->withHeaders($this->tenantHeaders($tenant2))
            ->postJson('/api/tenant/orders/'.$orderRev->id.'/items/'.$lineRev->id.'/remove', [
                'reason' => 'Guest cancelled',
            ])
            ->assertOk();

        $this->assertTrue(
            StockMovement::query()
                ->where('order_id', $orderRev->id)
                ->where('type', StockMovementType::Reversal)
                ->exists()
        );
        $this->assertGreaterThan($qtyBefore, (float) $ingredient2->fresh()->current_quantity);
    }

    public function test_sla_breach_and_complaint_resolution(): void
    {
        Carbon::setTestNow('2026-12-03 12:00:00');
        [$tenant, $table, $item] = $this->tenantWithMenu();
        $manager = User::factory()->manager($tenant)->create();
        $admin = User::factory()->admin($tenant)->create();

        $order = $this->placeOrder($tenant, $table, $item);
        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', ['status' => 'accepted'])
            ->assertOk();

        Carbon::setTestNow('2026-12-03 12:11:00');
        Artisan::call('orders:check-sla');
        $this->assertNotNull($order->fresh()->sla_breached_at);
        $this->assertGreaterThan(
            0,
            AppNotification::query()
                ->where('type', NotificationType::SlaBreached)
                ->where('order_id', $order->id)
                ->count()
        );

        $scan = $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/public/tables/'.$table->qr_token)
            ->assertOk();
        $guestToken = $scan->json('session.guest_token');

        $complaintId = $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/public/complaints', [
                'guest_token' => $guestToken,
                'type' => 'delay',
                'message' => 'Food is late',
                'order_id' => $order->id,
            ])
            ->assertCreated()
            ->json('complaint.id');

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/complaints/'.$complaintId.'/resolve', [
                'resolution_note' => 'Comp applied',
                'action' => 'none',
            ])
            ->assertOk()
            ->assertJsonPath('complaint.status', 'resolved');

        unset($admin);
    }

    /**
     * @return array{0: Tenant, 1: DiningTable, 2: MenuItem}
     */
    protected function tenantWithMenu(string $slug = 'shift-fail'): array
    {
        $tenant = Tenant::factory()->create([
            'slug' => $slug,
            'is_active' => true,
            'kitchen_sla_minutes' => 10,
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
     * @return array{0: Tenant, 1: DiningTable, 2: MenuItem, 3: InventoryItem}
     */
    protected function tenantWithRecipe(
        string $slug = 'shift-waste',
        float $openingQty = 10,
        InventoryDeductionMode $mode = InventoryDeductionMode::OnPreparing,
    ): array {
        $tenant = Tenant::factory()->create([
            'slug' => $slug,
            'is_active' => true,
            'restaurant_qr_token' => (string) Str::uuid(),
            'inventory_deduction_mode' => $mode,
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
        TenantContext::run($tenant, function () use ($tenant, $menuItem, $openingQty, &$ingredient) {
            $ingredient = InventoryItem::factory()->create([
                'tenant_id' => $tenant->id,
                'name' => 'Chicken',
                'sku' => 'CHK-'.$tenant->slug,
                'unit' => InventoryUnit::Kilogram,
                'current_quantity' => 0,
                'reorder_level' => 2,
                'cost_per_unit' => 100,
            ]);
            app(StockService::class)->adjust($ingredient, $openingQty, StockMovementType::Opening, [
                'note' => 'Opening',
            ]);
            MenuItemIngredient::query()->create([
                'tenant_id' => $tenant->id,
                'menu_item_id' => $menuItem->id,
                'inventory_item_id' => $ingredient->id,
                'quantity_per_serving' => 0.5,
                'is_optional' => false,
            ]);
        });

        return [$tenant, $table, $menuItem, $ingredient->fresh()];
    }

    protected function placeOrder(
        Tenant $tenant,
        DiningTable $table,
        MenuItem $item,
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
                'payment_method' => 'pay_at_table',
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
