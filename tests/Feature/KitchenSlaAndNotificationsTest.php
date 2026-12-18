<?php

namespace Tests\Feature;

use App\Enums\NotificationType;
use App\Http\Resources\OrderPayload;
use App\Models\AppNotification;
use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderStatusEvent;
use App\Models\Tenant;
use App\Models\User;
use App\Services\SeatingEngine;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class KitchenSlaAndNotificationsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_sla_breach_and_escalation_are_idempotent_with_frozen_clock(): void
    {
        Carbon::setTestNow('2026-12-03 12:00:00');
        [$tenant, $table, $item] = $this->tenantWithMenu();
        $manager = User::factory()->manager($tenant)->create();
        $admin = User::factory()->admin($tenant)->create();
        $order = $this->placeOrder($tenant, $table, $item);

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', [
                'status' => 'accepted',
            ])
            ->assertOk()
            ->assertJsonPath('order.sla.state', 'ok')
            ->assertJsonPath('order.sla.escalation_level', 0);

        $order->refresh();
        $this->assertNotNull($order->sla_due_at);
        $this->assertEquals('2026-12-03 12:10:00', $order->sla_due_at->format('Y-m-d H:i:s'));

        Carbon::setTestNow('2026-12-03 12:09:00');
        Artisan::call('orders:check-sla');
        $this->assertNull($order->fresh()->sla_breached_at);
        $this->assertSame(0, AppNotification::query()->where('type', NotificationType::SlaBreached)->count());

        Carbon::setTestNow('2026-12-03 12:10:00');
        Artisan::call('orders:check-sla');
        $order->refresh();
        $this->assertNotNull($order->sla_breached_at);
        $this->assertSame(1, $order->sla_escalation_level);

        $breachCount = AppNotification::query()
            ->where('type', NotificationType::SlaBreached)
            ->where('order_id', $order->id)
            ->count();
        $this->assertSame(2, $breachCount); // manager + admin

        Artisan::call('orders:check-sla');
        $this->assertSame(
            $breachCount,
            AppNotification::query()->where('type', NotificationType::SlaBreached)->where('order_id', $order->id)->count()
        );
        $this->assertSame(1, $order->fresh()->sla_escalation_level);

        Carbon::setTestNow('2026-12-03 12:15:00');
        Artisan::call('orders:check-sla');
        $order->refresh();
        $this->assertSame(2, $order->sla_escalation_level);
        $this->assertSame(
            2,
            AppNotification::query()->where('type', NotificationType::SlaEscalated)->where('order_id', $order->id)->count()
        );

        Artisan::call('orders:check-sla');
        $this->assertSame(
            2,
            AppNotification::query()->where('type', NotificationType::SlaEscalated)->where('order_id', $order->id)->count()
        );
        $this->assertTrue(
            OrderStatusEvent::query()->where('order_id', $order->id)->where('type', 'sla_breached')->exists()
        );
        $this->assertTrue(
            OrderStatusEvent::query()->where('order_id', $order->id)->where('type', 'sla_escalated')->exists()
        );
        unset($admin);
    }

    public function test_preparing_clears_breach_but_keeps_timeline_event(): void
    {
        Carbon::setTestNow('2026-12-03 12:00:00');
        [$tenant, $table, $item] = $this->tenantWithMenu();
        $manager = User::factory()->manager($tenant)->create();
        $order = $this->acceptOrder($tenant, $table, $item, $manager);

        Carbon::setTestNow('2026-12-03 12:11:00');
        Artisan::call('orders:check-sla');
        $this->assertNotNull($order->fresh()->sla_breached_at);

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', [
                'status' => 'preparing',
            ])
            ->assertOk()
            ->assertJsonPath('order.kitchen_started_at', fn ($v) => $v !== null);

        $order->refresh();
        $this->assertNull($order->sla_breached_at);
        $this->assertNotNull($order->kitchen_started_at);
        $this->assertTrue(
            OrderStatusEvent::query()->where('order_id', $order->id)->where('type', 'sla_breached')->exists()
        );
    }

    public function test_new_order_notification_dedupes_and_targets_managers(): void
    {
        [$tenant, $table, $item] = $this->tenantWithMenu();
        $manager = User::factory()->manager($tenant)->create();
        $order = $this->placeOrder($tenant, $table, $item);

        $managerNotes = AppNotification::query()
            ->where('user_id', $manager->id)
            ->where('type', NotificationType::NewOrderPending)
            ->where('order_id', $order->id)
            ->get();
        $this->assertCount(1, $managerNotes);

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/notifications')
            ->assertOk()
            ->assertJsonPath('notifications.0.type', 'new_order_pending');

        $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('unread_count', $unreadBefore = AppNotification::query()
                ->where('user_id', $manager->id)
                ->whereNull('read_at')
                ->count());

        $id = $managerNotes->first()->id;
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/notifications/'.$id.'/read')
            ->assertOk();

        $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('unread_count', $unreadBefore - 1);
    }

    public function test_notifications_are_tenant_isolated(): void
    {
        [$blink, $blinkTable, $blinkItem] = $this->tenantWithMenu('blink');
        [$other] = $this->tenantWithMenu('other');
        $blinkManager = User::factory()->manager($blink)->create();
        $otherManager = User::factory()->manager($other)->create();

        $this->placeOrder($blink, $blinkTable, $blinkItem);

        Sanctum::actingAs($otherManager);
        $this->withHeaders($this->tenantHeaders($other))
            ->getJson('/api/tenant/notifications')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        Sanctum::actingAs($blinkManager);
        $this->withHeaders($this->tenantHeaders($blink))
            ->getJson('/api/tenant/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('unread_count', fn ($c) => $c >= 1);
    }

    public function test_delivered_sets_food_delivered_at_and_calls_reassign(): void
    {
        [$tenant, $table, $item] = $this->tenantWithMenu();
        $manager = User::factory()->manager($tenant)->create();
        $order = $this->readyOrder($tenant, $table, $item, $manager, $manager);

        $this->mock(SeatingEngine::class, function ($mock) {
            $mock->shouldReceive('reassign')->atLeast()->once()->andReturn(0);
        });

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', [
                'status' => 'delivered',
            ])
            ->assertOk()
            ->assertJsonPath('order.status', 'delivered');

        $session = $order->fresh(['tableSession'])->tableSession;
        $this->assertNotNull($session?->food_delivered_at);
    }

    public function test_sla_warning_state_near_due(): void
    {
        Carbon::setTestNow('2026-12-03 12:00:00');
        [$tenant, $table, $item] = $this->tenantWithMenu();
        $manager = User::factory()->manager($tenant)->create();
        $order = $this->acceptOrder($tenant, $table, $item, $manager);

        Carbon::setTestNow('2026-12-03 12:08:00');
        $order->refresh();
        $sla = OrderPayload::make($order)['sla'];
        $this->assertSame('warning', $sla['state']);
        $this->assertLessThanOrEqual(120, $sla['seconds_remaining']);
    }

    protected function acceptOrder(Tenant $tenant, DiningTable $table, MenuItem $item, User $manager): Order
    {
        $order = $this->placeOrder($tenant, $table, $item);
        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', [
                'status' => 'accepted',
            ])
            ->assertOk();

        return $order->fresh(['items', 'payment', 'tableSession']);
    }

    protected function readyOrder(
        Tenant $tenant,
        DiningTable $table,
        MenuItem $item,
        User $manager,
        User $floorActor,
    ): Order {
        $order = $this->acceptOrder($tenant, $table, $item, $manager);

        Sanctum::actingAs($floorActor);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', [
                'status' => 'preparing',
            ])
            ->assertOk();
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', [
                'status' => 'ready',
            ])
            ->assertOk();

        return $order->fresh(['items', 'payment', 'tableSession']);
    }

    /**
     * @return array{0: Tenant, 1: DiningTable, 2: MenuItem}
     */
    protected function tenantWithMenu(string $slug = 'blink'): array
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
            'description' => 'Test',
            'price' => 500,
            'currency' => 'PKR',
            'prep_minutes' => 15,
            'is_available' => true,
            'sort_order' => 1,
        ]);

        return [$tenant, $table, $item];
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

        return Order::query()->with(['items', 'payment', 'tableSession'])->findOrFail($orderId);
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
