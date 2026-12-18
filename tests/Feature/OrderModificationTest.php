<?php

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderModificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirm_sets_confirmed_at_and_reject_requires_reason(): void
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
                'rejection_note' => 'No burgers left',
            ])
            ->assertOk()
            ->assertJsonPath('order.status', 'cancelled')
            ->assertJsonPath('order.status_label', 'Unapproved')
            ->assertJsonPath('order.rejection_reason_code', 'out_of_stock');

        $order2 = $this->placeOrder($tenant, $table, $item, 'pay_at_table', 1);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order2->id.'/transition', [
                'status' => 'accepted',
            ])
            ->assertOk()
            ->assertJsonPath('order.status', 'accepted')
            ->assertJsonPath('order.status_label', 'Order confirmed');

        $this->assertNotNull($order2->fresh()->confirmed_at);
        $this->assertSame($manager->id, $order2->fresh()->confirmed_by);
    }

    public function test_partial_and_whole_removal_recalculates_totals(): void
    {
        [$tenant, $table, $item] = $this->tenantWithMenu();
        $manager = User::factory()->manager($tenant)->create();
        $order = $this->placeOrder($tenant, $table, $item, 'pay_at_table', 3);
        $line = $order->items()->firstOrFail();

        // 3 * 500 = 1500, tax 5% = 75, total 1575
        $this->assertEquals(1575.0, (float) $order->total);

        Sanctum::actingAs($manager);
        $partial = $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/orders/'.$order->id.'/items/'.$line->id.'/remove', [
                'reason' => 'Guest changed mind',
                'quantity' => 1,
            ])
            ->assertOk();

        // 2 * 500 = 1000 + 50 tax = 1050
        $this->assertEquals(1050.0, (float) $partial->json('order.total'));
        $this->assertEquals(2, $partial->json('order.items.0.quantity'));

        $line->refresh();
        $whole = $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/orders/'.$order->id.'/items/'.$line->id.'/remove', [
                'reason' => 'Cancel rest',
            ])
            ->assertOk();

        $this->assertSame('cancelled', $whole->json('order.status'));
        $this->assertSame([], $whole->json('order.items'));
        $this->assertEquals(0.0, (float) $whole->json('order.total'));
    }

    public function test_paid_payment_marks_refund_due_after_reduction(): void
    {
        [$tenant, $table, $item] = $this->tenantWithMenu();
        $manager = User::factory()->manager($tenant)->create();
        $order = $this->placeOrder($tenant, $table, $item, 'card', 2);
        $line = $order->items()->firstOrFail();

        $this->assertSame(PaymentStatus::Paid, $order->payment->status);

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/orders/'.$order->id.'/items/'.$line->id.'/remove', [
                'reason' => 'Partial refund',
                'quantity' => 1,
            ])
            ->assertOk()
            ->assertJsonPath('order.payment.status', 'refund_due');

        $this->assertEquals(525.0, (float) $order->fresh()->payment->amount);
    }

    public function test_modification_blocked_after_delivery(): void
    {
        [$tenant, $table, $item] = $this->tenantWithMenu();
        $manager = User::factory()->manager($tenant)->create();
        $kitchen = User::factory()->manager($tenant)->create();
        $waiter = User::factory()->manager($tenant)->create();

        $order = $this->placeOrder($tenant, $table, $item);
        $line = $order->items()->firstOrFail();

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', ['status' => 'accepted'])
            ->assertOk();

        Sanctum::actingAs($kitchen);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', ['status' => 'preparing'])
            ->assertOk();
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', ['status' => 'ready'])
            ->assertOk();

        Sanctum::actingAs($waiter);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', ['status' => 'delivered'])
            ->assertOk();

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/orders/'.$order->id.'/items/'.$line->id.'/remove', [
                'reason' => 'Too late',
                'acknowledge_waste' => true,
            ])
            ->assertUnprocessable();
    }

    public function test_preparing_removal_requires_waste_ack(): void
    {
        [$tenant, $table, $item] = $this->tenantWithMenu();
        $manager = User::factory()->manager($tenant)->create();
        $kitchen = User::factory()->manager($tenant)->create();
        $order = $this->placeOrder($tenant, $table, $item, 'pay_at_table', 2);
        $line = $order->items()->firstOrFail();

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', ['status' => 'accepted'])
            ->assertOk();
        Sanctum::actingAs($kitchen);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/floor/orders/'.$order->id.'/transition', ['status' => 'preparing'])
            ->assertOk();

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/orders/'.$order->id.'/items/'.$line->id.'/remove', [
                'reason' => 'Waste',
                'quantity' => 1,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['acknowledge_waste']);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/orders/'.$order->id.'/items/'.$line->id.'/remove', [
                'reason' => 'Waste',
                'quantity' => 1,
                'acknowledge_waste' => true,
            ])
            ->assertOk();
    }

    public function test_cross_tenant_modification_is_isolated(): void
    {
        [$blink, $blinkTable, $blinkItem] = $this->tenantWithMenu('blink');
        [$other] = $this->tenantWithMenu('other');
        $order = $this->placeOrder($blink, $blinkTable, $blinkItem);
        $line = $order->items()->firstOrFail();
        $otherManager = User::factory()->manager($other)->create();

        Sanctum::actingAs($otherManager);
        $this->withHeaders($this->tenantHeaders($other))
            ->postJson('/api/tenant/orders/'.$order->id.'/items/'.$line->id.'/remove', [
                'reason' => 'Cross',
            ])
            ->assertNotFound();
    }

    /**
     * @return array{0: Tenant, 1: DiningTable, 2: MenuItem}
     */
    protected function tenantWithMenu(string $slug = 'blink'): array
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
