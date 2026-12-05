<?php

namespace Tests\Feature;

use App\Enums\InventoryUnit;
use App\Enums\QueueEntryStatus;
use App\Enums\SessionCloseReason;
use App\Enums\SessionStatus;
use App\Enums\StockMovementType;
use App\Enums\TableStatus;
use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\InventoryItem;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemIngredient;
use App\Models\QueueEntry;
use App\Models\StockMovement;
use App\Models\TableSession;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Inventory\StockService;
use App\Services\TableSessionService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HappyPathShiftTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_shift_from_restaurant_qr_to_next_queue_update(): void
    {
        [$tenant, $table, $menuItem, $ingredient] = $this->tenantWithRecipe();
        $manager = User::factory()->manager($tenant)->create();

        // Occupy the only table so restaurant QR join queues.
        $blocker = app(TableSessionService::class)->openOrReuse($table);
        app(TableSessionService::class)->confirmPartySize($blocker, 2);
        $this->assertSame(TableStatus::Occupied, $table->fresh()->status);

        $headers = $this->tenantHeaders($tenant);

        $joinA = $this->withHeaders($headers)
            ->postJson('/api/public/restaurant/'.$tenant->restaurant_qr_token.'/join', [
                'party_size' => 2,
                'guest_name' => 'Party A',
                'client_token' => (string) Str::uuid(),
            ])
            ->assertCreated()
            ->assertJsonPath('mode', 'queued');

        $queueTokenA = $joinA->json('queue_token');
        $entryA = QueueEntry::query()->where('queue_token', $queueTokenA)->firstOrFail();
        $this->assertSame(QueueEntryStatus::Waiting, $entryA->status);

        $joinB = $this->withHeaders($headers)
            ->postJson('/api/public/restaurant/'.$tenant->restaurant_qr_token.'/join', [
                'party_size' => 2,
                'guest_name' => 'Party B',
                'client_token' => (string) Str::uuid(),
            ])
            ->assertCreated()
            ->assertJsonPath('mode', 'queued');

        $entryB = QueueEntry::query()->where('queue_token', $joinB->json('queue_token'))->firstOrFail();
        $this->assertSame(QueueEntryStatus::Waiting, $entryB->status);

        // Free the blocking session so the table can be assigned.
        Sanctum::actingAs($manager);
        $this->withHeaders($headers)
            ->postJson('/api/tenant/table-sessions/'.$blocker->id.'/close', [
                'close_reason' => SessionCloseReason::ManagerClosed->value,
            ])
            ->assertOk();

        // Floor marks table available (triggers reassign) or assigns Party A explicitly.
        Sanctum::actingAs($manager);
        $this->withHeaders($headers)
            ->postJson('/api/tenant/tables/'.$table->id.'/status', [
                'status' => TableStatus::Available->value,
            ])
            ->assertOk();

        $entryA->refresh();
        if ($entryA->status !== QueueEntryStatus::Assigned) {
            $this->withHeaders($headers)
                ->postJson('/api/tenant/queue/'.$entryA->id.'/assign', [
                    'table_id' => $table->id,
                ])
                ->assertOk()
                ->assertJsonPath('entry.status', QueueEntryStatus::Assigned->value);
        }
        $this->assertSame($table->id, $entryA->fresh()->assigned_table_id);

        // Table scan with queue token seats the party (party size prefilled).
        $scan = $this->withHeaders($headers)
            ->getJson('/api/public/tables/'.$table->qr_token.'?queue_token='.$queueTokenA)
            ->assertOk();

        $guestToken = $scan->json('session.guest_token');
        $this->assertNotEmpty($guestToken);
        $this->assertSame(QueueEntryStatus::Seated, $entryA->fresh()->status);

        if ($scan->json('requires_party_size')) {
            $this->withHeaders($headers)
                ->postJson('/api/public/tables/'.$table->qr_token.'/party-size', [
                    'guest_token' => $guestToken,
                    'party_size' => 2,
                ])
                ->assertOk();
        }

        $orderId = $this->withHeaders($headers)
            ->postJson('/api/public/orders', [
                'guest_token' => $guestToken,
                'payment_method' => 'pay_at_table',
                'items' => [
                    ['menu_item_id' => $menuItem->id, 'quantity' => 2],
                ],
            ])
            ->assertCreated()
            ->json('order.id');

        Sanctum::actingAs($manager);
        $this->withHeaders($headers)
            ->postJson('/api/tenant/floor/orders/'.$orderId.'/transition', [
                'status' => 'accepted',
            ])
            ->assertOk()
            ->assertJsonPath('order.status', 'accepted');

        $this->withHeaders($headers)
            ->postJson('/api/tenant/floor/orders/'.$orderId.'/transition', [
                'status' => 'preparing',
            ])
            ->assertOk();

        // Recipe auto-usage on preparing (2 servings * 0.5 = 1.0).
        $this->assertEqualsWithDelta(9.0, (float) $ingredient->fresh()->current_quantity, 0.001);
        $this->assertSame(
            1,
            StockMovement::query()->where('order_id', $orderId)->where('type', StockMovementType::Usage)->count()
        );

        $this->withHeaders($headers)
            ->postJson('/api/tenant/floor/orders/'.$orderId.'/transition', [
                'status' => 'ready',
            ])
            ->assertOk();

        $this->withHeaders($headers)
            ->postJson('/api/tenant/floor/orders/'.$orderId.'/transition', [
                'status' => 'delivered',
            ])
            ->assertOk()
            ->assertJsonPath('order.status', 'delivered');

        $session = TableSession::query()->where('guest_token', $guestToken)->firstOrFail();
        $this->assertSame(SessionStatus::Dining, $session->status);

        $this->withHeaders($headers)
            ->postJson('/api/tenant/table-sessions/'.$session->id.'/close', [
                'close_reason' => SessionCloseReason::Paid->value,
            ])
            ->assertOk()
            ->assertJsonPath('session.status', SessionStatus::Closed->value);

        // Make table available again — next waiter (Party B) should be assigned.
        Sanctum::actingAs($manager);
        $this->withHeaders($headers)
            ->postJson('/api/tenant/tables/'.$table->id.'/status', [
                'status' => TableStatus::Available->value,
            ])
            ->assertOk();

        $entryB->refresh();
        $this->assertSame(QueueEntryStatus::Assigned, $entryB->status);
        $this->assertSame($table->id, $entryB->assigned_table_id);
    }

    /**
     * @return array{0: Tenant, 1: DiningTable, 2: MenuItem, 3: InventoryItem}
     */
    protected function tenantWithRecipe(string $slug = 'shift-happy'): array
    {
        $tenant = Tenant::factory()->create([
            'slug' => $slug,
            'is_active' => true,
            'restaurant_qr_token' => (string) Str::uuid(),
            'kitchen_sla_minutes' => 10,
        ]);
        $floor = Floor::factory()->create(['tenant_id' => $tenant->id]);
        $table = DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
            'capacity' => 4,
            'status' => TableStatus::Available,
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
            'name' => 'Shift Burger',
            'price' => 500,
            'currency' => 'PKR',
            'prep_minutes' => 15,
            'is_available' => true,
            'sort_order' => 0,
        ]);

        $ingredient = null;
        TenantContext::run($tenant, function () use ($tenant, $menuItem, &$ingredient) {
            $ingredient = InventoryItem::factory()->create([
                'tenant_id' => $tenant->id,
                'name' => 'Patty',
                'sku' => 'PAT-'.$tenant->slug,
                'unit' => InventoryUnit::Kilogram,
                'current_quantity' => 0,
                'reorder_level' => 2,
                'cost_per_unit' => 100,
            ]);
            app(StockService::class)->adjust($ingredient, 10, StockMovementType::Opening, [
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
