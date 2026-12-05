<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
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

class ComplaintLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_complaint_lifecycle_and_resolve_with_removal(): void
    {
        [$tenant, $table, $item] = $this->tenantWithMenu();
        $manager = User::factory()->manager($tenant)->create();
        [$guestToken, $order] = $this->placeOrderWithGuest($tenant, $table, $item, 2);
        $lineId = $order->items()->firstOrFail()->id;

        $created = $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/public/complaints', [
                'guest_token' => $guestToken,
                'type' => 'wrong_item',
                'message' => 'Got the wrong burger',
                'order_id' => $order->id,
            ])
            ->assertCreated()
            ->assertJsonPath('complaint.status', 'open')
            ->assertJsonPath('complaint.priority', 'normal');

        $complaintId = $created->json('complaint.id');

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/public/complaints', [
                'guest_token' => $guestToken,
                'type' => 'delay',
                'message' => 'Still waiting',
            ])
            ->assertCreated()
            ->assertJsonPath('complaint.priority', 'high');

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/complaints?status=open&type=wrong_item')
            ->assertOk()
            ->assertJsonCount(1, 'complaints');

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/complaints/'.$complaintId.'/resolve', [
                'resolution_note' => 'Removed wrong item',
                'action' => 'remove_item',
                'order_item_id' => $lineId,
            ])
            ->assertOk()
            ->assertJsonPath('complaint.status', 'resolved');

        $order->refresh();
        $this->assertSame(0, $order->items()->count());
        $this->assertSame(OrderStatus::Cancelled, $order->status);
    }

    public function test_cross_tenant_complaint_isolation(): void
    {
        [$blink, $blinkTable, $blinkItem] = $this->tenantWithMenu('blink');
        [$other] = $this->tenantWithMenu('other');
        [$guestToken] = $this->placeOrderWithGuest($blink, $blinkTable, $blinkItem);

        $complaintId = $this->withHeaders($this->tenantHeaders($blink))
            ->postJson('/api/public/complaints', [
                'guest_token' => $guestToken,
                'type' => 'billing',
                'message' => 'Overcharged',
            ])
            ->assertCreated()
            ->json('complaint.id');

        $otherManager = User::factory()->manager($other)->create();
        Sanctum::actingAs($otherManager);
        $this->withHeaders($this->tenantHeaders($other))
            ->getJson('/api/tenant/complaints/'.$complaintId)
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

    /**
     * @return array{0: string, 1: Order}
     */
    protected function placeOrderWithGuest(
        Tenant $tenant,
        DiningTable $table,
        MenuItem $item,
        int $quantity = 1,
    ): array {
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

        return [$guestToken, Order::query()->with('items')->findOrFail($orderId)];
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
