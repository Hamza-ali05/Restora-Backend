<?php

namespace Tests\Feature;

use App\Enums\QueueEntryStatus;
use App\Enums\SessionStatus;
use App\Enums\TableStatus;
use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\QueueEntry;
use App\Models\TableSession;
use App\Models\Tenant;
use App\Models\User;
use App\Services\SeatingEngine;
use App\Support\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SeatingQueueTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_restaurant_join_and_queue_status(): void
    {
        [$tenant, $table] = $this->occupiedRestaurant();

        $show = $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/public/restaurant/'.$tenant->restaurant_qr_token);
        $show->assertOk()
            ->assertJsonPath('walk_in_available', false)
            ->assertJsonPath('restaurant.name', $tenant->name);

        $join = $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/public/restaurant/'.$tenant->restaurant_qr_token.'/join', [
                'party_size' => 2,
                'guest_name' => 'Ali',
                'client_token' => (string) Str::uuid(),
            ]);

        $join->assertCreated()
            ->assertJsonPath('mode', 'queued')
            ->assertJsonStructure(['queue_token', 'entry' => ['estimated_wait' => ['min', 'max']]]);

        $min = $join->json('entry.estimated_wait.min');
        $max = $join->json('entry.estimated_wait.max');
        $this->assertGreaterThanOrEqual(30, $min);
        $this->assertLessThanOrEqual(80, $max);

        $token = $join->json('queue_token');
        $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/public/queue/'.$token)
            ->assertOk()
            ->assertJsonPath('entry.status', QueueEntryStatus::Waiting->value);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/public/queue/'.$token.'/cancel')
            ->assertOk()
            ->assertJsonPath('entry.status', QueueEntryStatus::Cancelled->value);
    }

    public function test_walk_in_then_scan_seats_and_prefills_party_size(): void
    {
        $tenant = Tenant::factory()->create([
            'slug' => 'blink',
            'is_active' => true,
            'restaurant_qr_token' => (string) Str::uuid(),
        ]);
        $floor = Floor::factory()->create(['tenant_id' => $tenant->id]);
        $table = DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
            'capacity' => 4,
            'status' => TableStatus::Available,
            'qr_token' => (string) Str::uuid(),
        ]);

        $join = $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/public/restaurant/'.$tenant->restaurant_qr_token.'/join', [
                'party_size' => 3,
                'client_token' => (string) Str::uuid(),
            ])
            ->assertCreated();

        $this->assertSame('walk_in', $join->json('mode'));
        $queueToken = $join->json('queue_token');

        $scan = $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/public/tables/'.$table->qr_token.'?queue_token='.$queueToken);

        $scan->assertOk();
        $this->assertFalse($scan->json('requires_party_size'));
        $this->assertSame(3, $scan->json('session.party_size'));

        $entry = QueueEntry::query()->where('queue_token', $queueToken)->firstOrFail();
        $this->assertSame(QueueEntryStatus::Seated, $entry->status);
    }

    public function test_manager_queue_and_forecast_endpoints(): void
    {
        [$tenant, $table] = $this->occupiedRestaurant();
        $manager = User::factory()->manager($tenant)->create();

        Sanctum::actingAs($manager);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/queue', ['party_size' => 2, 'guest_name' => 'Walk-in'])
            ->assertCreated();

        $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/queue')
            ->assertOk()
            ->assertJsonStructure(['entries']);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/seating/forecast')
            ->assertOk()
            ->assertJsonStructure(['tables' => [['table', 'estimated_free_at', 'estimate_basis']]]);
    }

    public function test_manager_can_reserve_table_with_time_window(): void
    {
        $tenant = Tenant::factory()->create([
            'slug' => 'blink',
            'is_active' => true,
            'restaurant_qr_token' => (string) Str::uuid(),
        ]);
        $floor = Floor::factory()->create(['tenant_id' => $tenant->id]);
        $table = DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
            'capacity' => 4,
            'status' => TableStatus::Available,
            'label' => 'T-12',
            'code' => 'T-12',
        ]);
        $manager = User::factory()->manager($tenant)->create();

        Sanctum::actingAs($manager);

        $from = now()->addHour()->seconds(0);
        $until = $from->copy()->addHours(2);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/queue', [
                'party_size' => 3,
                'guest_name' => 'Reserved Guest',
                'table_id' => $table->id,
                'reserved_from' => $from->toIso8601String(),
                'reserved_until' => $until->toIso8601String(),
            ])
            ->assertCreated()
            ->assertJsonPath('mode', 'reserved')
            ->assertJsonPath('entry.assigned_table.id', $table->id)
            ->assertJsonPath('entry.status', QueueEntryStatus::Assigned->value);

        $this->assertSame(TableStatus::Reserved, $table->fresh()->status);
        $entry = QueueEntry::query()->firstOrFail();
        $this->assertNotNull($entry->reserved_from);
        $this->assertNotNull($entry->reserved_until);
    }

    public function test_queue_process_expires_holds(): void
    {
        $tenant = Tenant::factory()->create([
            'slug' => 'hold',
            'is_active' => true,
            'restaurant_qr_token' => (string) Str::uuid(),
        ]);
        $floor = Floor::factory()->create(['tenant_id' => $tenant->id]);
        DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
            'capacity' => 4,
            'status' => TableStatus::Available,
        ]);

        TenantContext::run($tenant, function () use ($tenant) {
            $result = app(SeatingEngine::class)->join($tenant, 2);
            $result['entry']->forceFill([
                'hold_expires_at' => now()->subMinute(),
            ])->save();
        });

        Artisan::call('queue:process');

        $this->assertSame(
            QueueEntryStatus::NoShow,
            QueueEntry::query()->firstOrFail()->status
        );
    }

    public function test_cross_tenant_queue_isolation(): void
    {
        [$blink] = $this->occupiedRestaurant('blink');
        [$other] = $this->occupiedRestaurant('other');

        $join = $this->withHeaders($this->tenantHeaders($blink))
            ->postJson('/api/public/restaurant/'.$blink->restaurant_qr_token.'/join', [
                'party_size' => 2,
                'client_token' => (string) Str::uuid(),
            ])
            ->assertCreated();

        $token = $join->json('queue_token');

        $this->withHeaders($this->tenantHeaders($other))
            ->getJson('/api/public/queue/'.$token)
            ->assertNotFound();
    }

    public function test_join_is_rate_limited(): void
    {
        $tenant = Tenant::factory()->create([
            'slug' => 'throttle',
            'is_active' => true,
            'restaurant_qr_token' => (string) Str::uuid(),
        ]);
        $floor = Floor::factory()->create(['tenant_id' => $tenant->id]);
        DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
            'capacity' => 4,
            'status' => TableStatus::Occupied,
        ]);

        config(['restora.queue.join_per_minute' => 2]);
        // Rebuild rate limiter with new config
        app('Illuminate\Cache\RateLimiter')->for('queue-join', function () {
            return Limit::perMinute(2)->by('test-ip');
        });

        $headers = $this->tenantHeaders($tenant) + ['REMOTE_ADDR' => '203.0.113.10'];

        $this->withHeaders($headers)
            ->postJson('/api/public/restaurant/'.$tenant->restaurant_qr_token.'/join', [
                'party_size' => 2,
                'client_token' => (string) Str::uuid(),
            ])
            ->assertCreated();

        $this->withHeaders($headers)
            ->postJson('/api/public/restaurant/'.$tenant->restaurant_qr_token.'/join', [
                'party_size' => 2,
                'client_token' => (string) Str::uuid(),
            ])
            ->assertCreated();

        $this->withHeaders($headers)
            ->postJson('/api/public/restaurant/'.$tenant->restaurant_qr_token.'/join', [
                'party_size' => 2,
                'client_token' => (string) Str::uuid(),
            ])
            ->assertStatus(429);
    }

    /**
     * @return array{0: Tenant, 1: DiningTable}
     */
    protected function occupiedRestaurant(string $slug = 'blink'): array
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
            'status' => TableStatus::Occupied,
            'qr_token' => (string) Str::uuid(),
        ]);

        TableSession::factory()->forTable($table)->create([
            'status' => SessionStatus::Preparing,
            'first_order_at' => now()->subMinutes(5),
            'food_delivered_at' => null,
            'estimated_free_at' => now()->addMinutes(65),
        ]);

        return [$tenant, $table];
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
