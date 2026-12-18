<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\Order;
use App\Models\TableSession;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SalesEndpointTest extends TestCase
{
    use RefreshDatabase;

    public function test_sales_counts_only_delivered_orders_for_the_day(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'sales-blink', 'is_active' => true]);
        $owner = User::factory()->superAdmin($tenant)->create();
        $floor = Floor::factory()->create(['tenant_id' => $tenant->id]);
        $table = DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
        ]);
        $session = TableSession::factory()->create([
            'tenant_id' => $tenant->id,
            'dining_table_id' => $table->id,
        ]);

        $this->makeOrder($tenant->id, $table->id, $session->id, [
            'status' => OrderStatus::Delivered,
            'total' => 1500,
            'subtotal' => 1300,
            'tax' => 200,
            'delivered_at' => now(),
        ]);
        $this->makeOrder($tenant->id, $table->id, $session->id, [
            'status' => OrderStatus::Preparing,
            'total' => 900,
            'subtotal' => 800,
            'tax' => 100,
            'delivered_at' => null,
        ]);
        $this->makeOrder($tenant->id, $table->id, $session->id, [
            'status' => OrderStatus::Delivered,
            'total' => 700,
            'subtotal' => 600,
            'tax' => 100,
            'delivered_at' => now()->subDay(),
        ]);

        Sanctum::actingAs($owner);

        $this->withHeaders([
            'X-Tenant-Slug' => $tenant->slug,
            'Origin' => 'http://'.$tenant->slug.'.localhost:5173',
            'Referer' => 'http://'.$tenant->slug.'.localhost:5173/',
        ])
            ->getJson('/api/tenant/sales?date='.now()->toDateString())
            ->assertOk()
            ->assertJsonPath('summary.completed_orders', 1)
            ->assertJsonPath('summary.total', 1500)
            ->assertJsonPath('summary.gross_sales', 1300)
            ->assertJsonPath('total', 1);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function makeOrder(string $tenantId, string $tableId, string $sessionId, array $overrides): Order
    {
        return Order::query()->create(array_merge([
            'tenant_id' => $tenantId,
            'dining_table_id' => $tableId,
            'table_session_id' => $sessionId,
            'order_number' => 'O-'.Str::upper(Str::random(6)),
            'status' => OrderStatus::Pending,
            'payment_method' => PaymentMethod::PayAtTable->value,
            'subtotal' => 100,
            'tax' => 0,
            'total' => 100,
            'currency' => 'PKR',
        ], $overrides));
    }
}
