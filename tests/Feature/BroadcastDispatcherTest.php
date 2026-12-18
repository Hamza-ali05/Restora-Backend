<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Events\Broadcast\OrderStatusChanged;
use App\Events\Broadcast\OrderStatusChangedNow;
use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\TableSession;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BroadcastDispatcher;
use App\Services\OrderWorkflow;
use App\Support\TenantChannels;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class BroadcastDispatcherTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_status_changed_payload_and_channels(): void
    {
        Event::fake([OrderStatusChangedNow::class, OrderStatusChanged::class]);

        [$tenant, $table, $session, $order] = $this->seedAcceptedOrder();
        $manager = User::factory()->manager($tenant)->create();

        app(OrderWorkflow::class)->transition($order, OrderStatus::Preparing, $manager);

        Event::assertDispatched(OrderStatusChangedNow::class, function (OrderStatusChangedNow $event) use ($order, $tenant, $session) {
            $payload = $event->broadcastWith();
            $channels = collect($event->broadcastOn())->map(fn ($c) => $c->name)->all();

            $this->assertSame($tenant->id, $payload['tenant_id']);
            $this->assertSame($order->id, $payload['order_id']);
            $this->assertSame('accepted', $payload['from_status']);
            $this->assertSame('preparing', $payload['status']);
            $this->assertSame($order->dining_table_id, $payload['dining_table_id']);
            $this->assertSame($session->id, $payload['table_session_id']);

            $this->assertContains('private-tenant.'.$tenant->id.'.floor', $channels);
            $this->assertContains('private-tenant.'.$tenant->id.'.role.manager', $channels);
            $this->assertContains('private-guest.table.'.$session->id, $channels);

            return true;
        });
    }

    public function test_non_urgent_status_uses_queued_broadcast_event(): void
    {
        Event::fake([OrderStatusChangedNow::class, OrderStatusChanged::class]);

        [$tenant, $table, $session, $order] = $this->seedAcceptedOrder();
        $order->forceFill(['status' => OrderStatus::Pending])->save();
        $manager = User::factory()->manager($tenant)->create();

        app(OrderWorkflow::class)->transition($order->fresh(), OrderStatus::Accepted, $manager);

        Event::assertDispatched(OrderStatusChanged::class, function (OrderStatusChanged $event) {
            return ($event->broadcastWith()['status'] ?? null) === 'accepted'
                && ! $event instanceof OrderStatusChangedNow;
        });
        Event::assertNotDispatched(OrderStatusChangedNow::class);
    }

    public function test_after_commit_skips_broadcast_on_rollback(): void
    {
        Event::fake([OrderStatusChangedNow::class]);

        [$tenant, $table, $session, $order] = $this->seedAcceptedOrder();
        $dispatcher = app(BroadcastDispatcher::class);

        try {
            DB::transaction(function () use ($dispatcher, $order) {
                $dispatcher->orderStatusChanged($order, 'accepted');
                throw new RuntimeException('force rollback');
            });
        } catch (RuntimeException) {
            // expected
        }

        Event::assertNotDispatched(OrderStatusChangedNow::class);
    }

    public function test_after_commit_broadcasts_when_transaction_commits(): void
    {
        Event::fake([OrderStatusChangedNow::class]);

        [$tenant, $table, $session, $order] = $this->seedAcceptedOrder();
        $dispatcher = app(BroadcastDispatcher::class);

        DB::transaction(function () use ($dispatcher, $order) {
            $order->forceFill(['status' => OrderStatus::Preparing])->save();
            $dispatcher->orderStatusChanged($order->fresh(), 'accepted');
        });

        Event::assertDispatched(OrderStatusChangedNow::class, function (OrderStatusChangedNow $event) use ($order) {
            return $event->broadcastWith()['order_id'] === $order->id
                && $event->broadcastWith()['status'] === 'preparing';
        });
    }

    public function test_tenant_login_succeeds_when_broadcast_server_is_unreachable(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'dummy-key',
            'broadcasting.connections.reverb.secret' => 'dummy-secret',
            'broadcasting.connections.reverb.app_id' => 'dummy-app',
            'broadcasting.connections.reverb.options' => [
                'host' => '127.0.0.1',
                'port' => 1,
                'scheme' => 'http',
                'useTLS' => false,
            ],
        ]);

        $tenant = Tenant::factory()->create(['slug' => 'bcast-down', 'is_active' => true]);
        User::factory()->manager($tenant)->create([
            'email' => 'manager@example.com',
            'password' => 'secret-pass',
        ]);

        $this->withHeaders([
            'X-Tenant-Slug' => $tenant->slug,
            'Origin' => 'http://bcast-down.localhost:5173',
        ])->postJson('/api/auth/login', [
            'email' => 'manager@example.com',
            'password' => 'secret-pass',
        ])->assertOk();
    }

    public function test_tenant_channels_helpers_match_expected_names(): void
    {
        $tenantId = (string) Str::uuid();

        $this->assertSame(
            'private-tenant.'.$tenantId.'.floor',
            TenantChannels::floor($tenantId)->name,
        );
        $this->assertSame(
            'presence-tenant.'.$tenantId.'.staff',
            TenantChannels::staff($tenantId)->name,
        );
    }

    /**
     * @return array{0: Tenant, 1: DiningTable, 2: TableSession, 3: Order}
     */
    protected function seedAcceptedOrder(): array
    {
        $tenant = Tenant::factory()->create([
            'slug' => 'bcast-'.Str::lower(Str::random(6)),
            'is_active' => true,
            'kitchen_sla_minutes' => 10,
            'restaurant_qr_token' => (string) Str::uuid(),
        ]);
        $floor = Floor::factory()->create(['tenant_id' => $tenant->id]);
        $table = DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
            'capacity' => 4,
        ]);
        $session = TableSession::factory()->forTable($table)->withPartySize(2)->create();
        $category = MenuCategory::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Mains',
            'sort_order' => 1,
            'is_active' => true,
        ]);
        MenuItem::query()->create([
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

        $order = Order::query()->create([
            'tenant_id' => $tenant->id,
            'table_session_id' => $session->id,
            'dining_table_id' => $table->id,
            'order_number' => 'T-1001',
            'status' => OrderStatus::Accepted,
            'payment_method' => PaymentMethod::PayAtTable->value,
            'subtotal' => 500,
            'tax' => 0,
            'total' => 500,
            'currency' => 'PKR',
            'estimated_minutes' => 15,
            'confirmed_at' => now(),
            'sla_due_at' => now()->addMinutes(10),
            'sla_escalation_level' => 0,
        ]);

        return [$tenant, $table, $session, $order];
    }
}
