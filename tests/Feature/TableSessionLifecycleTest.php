<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\SessionCloseReason;
use App\Enums\SessionStatus;
use App\Enums\TableStatus;
use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\TableSession;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TableSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TableSessionLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_scan_reuses_same_session_for_concurrent_guests(): void
    {
        [$tenant, $table] = $this->tenantWithTable();

        $first = $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/public/tables/'.$table->qr_token);
        $first->assertOk();
        $sessionId = $first->json('session.id');
        $this->assertTrue($first->json('requires_party_size'));
        $this->assertTrue($first->json('session.requires_party_size'));

        $second = $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/public/tables/'.$table->qr_token);
        $second->assertOk();
        $this->assertSame($sessionId, $second->json('session.id'));
        $this->assertSame(1, TableSession::query()->where('dining_table_id', $table->id)->count());

        $table->refresh();
        $this->assertSame(TableStatus::Occupied, $table->status);
    }

    public function test_party_size_required_before_order_and_capacity_validation(): void
    {
        [$tenant, $table, $item] = $this->tenantWithMenu();

        $scan = $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/public/tables/'.$table->qr_token)
            ->assertOk();

        $guestToken = $scan->json('session.guest_token');

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/public/orders', [
                'guest_token' => $guestToken,
                'payment_method' => 'pay_at_table',
                'items' => [
                    ['menu_item_id' => $item->id, 'quantity' => 1],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'party_size_required');

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/public/tables/'.$table->qr_token.'/party-size', [
                'guest_token' => $guestToken,
                'party_size' => $table->capacity + 4 + 1,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('suggest_manager_help', true);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/public/tables/'.$table->qr_token.'/party-size', [
                'guest_token' => $guestToken,
                'party_size' => 2,
            ])
            ->assertOk()
            ->assertJsonPath('requires_party_size', false);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/public/orders', [
                'guest_token' => $guestToken,
                'payment_method' => 'pay_at_table',
                'items' => [
                    ['menu_item_id' => $item->id, 'quantity' => 1],
                ],
            ])
            ->assertCreated();

        $session = TableSession::query()->where('guest_token', $guestToken)->firstOrFail();
        $this->assertSame(SessionStatus::Ordering, $session->status);
        $this->assertNotNull($session->first_order_at);
        $this->assertNotNull($session->estimated_free_at);
    }

    public function test_delivered_moves_session_to_dining_and_recalculates_estimate(): void
    {
        [$tenant, $table, $item] = $this->tenantWithMenu();
        $manager = User::factory()->manager($tenant)->create();
        $kitchen = User::factory()->manager($tenant)->create();
        $waiter = User::factory()->manager($tenant)->create();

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
                    ['menu_item_id' => $item->id, 'quantity' => 1],
                ],
            ])
            ->assertCreated()
            ->json('order.id');

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$orderId.'/transition', [
                'status' => OrderStatus::Accepted->value,
            ])
            ->assertOk();

        Sanctum::actingAs($kitchen);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$orderId.'/transition', [
                'status' => OrderStatus::Preparing->value,
            ])
            ->assertOk();
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$orderId.'/transition', [
                'status' => OrderStatus::Ready->value,
            ])
            ->assertOk();

        Sanctum::actingAs($waiter);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$orderId.'/transition', [
                'status' => OrderStatus::Delivered->value,
            ])
            ->assertOk();

        $session = TableSession::query()->where('guest_token', $guestToken)->firstOrFail();
        $this->assertSame(SessionStatus::Dining, $session->status);
        $this->assertNotNull($session->food_delivered_at);
        $this->assertNotNull($session->estimated_free_at);
        $this->assertSame('dining', $session->estimate_basis?->value);
    }

    public function test_waiter_can_close_session_and_table_becomes_cleaning(): void
    {
        [$tenant, $table] = $this->tenantWithTable();
        $waiter = User::factory()->manager($tenant)->create();

        $session = app(TableSessionService::class)->openOrReuse($table);
        app(TableSessionService::class)->confirmPartySize($session, 2);

        Sanctum::actingAs($waiter);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/table-sessions/'.$session->id.'/close', [
                'close_reason' => SessionCloseReason::Paid->value,
            ])
            ->assertOk()
            ->assertJsonPath('session.status', SessionStatus::Closed->value)
            ->assertJsonPath('session.table_status', TableStatus::Cleaning->value);

        $this->assertSame(SessionStatus::Closed, $session->fresh()->status);
        $this->assertSame(TableStatus::Cleaning, $table->fresh()->status);
    }

    public function test_expire_command_closes_idle_sessions_after_delivery(): void
    {
        [$tenant, $table] = $this->tenantWithTable();
        $service = app(TableSessionService::class);
        $session = $service->openOrReuse($table);
        $service->confirmPartySize($session, 2);

        $session->forceFill([
            'status' => SessionStatus::Dining,
            'first_order_at' => now()->subHours(6),
            'food_delivered_at' => now()->subHours(5),
            'estimated_free_at' => now()->subHours(4),
        ])->save();

        Artisan::call('sessions:expire');

        $session->refresh();
        $this->assertSame(SessionStatus::Closed, $session->status);
        $this->assertSame(SessionCloseReason::Expired, $session->close_reason);
        $this->assertSame(TableStatus::Cleaning, $table->fresh()->status);
    }

    public function test_cross_tenant_close_is_isolated(): void
    {
        [$blink, $blinkTable] = $this->tenantWithTable('blink');
        [$other] = $this->tenantWithTable('other');
        $blinkManager = User::factory()->manager($blink)->create();
        $otherManager = User::factory()->manager($other)->create();

        $session = app(TableSessionService::class)->openOrReuse($blinkTable);

        Sanctum::actingAs($otherManager);
        $this->withHeaders($this->tenantHeaders($other))
            ->postJson('/api/tenant/table-sessions/'.$session->id.'/close')
            ->assertNotFound();

        Sanctum::actingAs($blinkManager);
        $this->withHeaders($this->tenantHeaders($blink))
            ->postJson('/api/tenant/table-sessions/'.$session->id.'/close')
            ->assertOk();
    }

    /**
     * @return array{0: Tenant, 1: DiningTable}
     */
    protected function tenantWithTable(string $slug = 'blink'): array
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

        return [$tenant, $table];
    }

    /**
     * @return array{0: Tenant, 1: DiningTable, 2: MenuItem}
     */
    protected function tenantWithMenu(): array
    {
        [$tenant, $table] = $this->tenantWithTable();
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
            'description' => 'Test',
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
