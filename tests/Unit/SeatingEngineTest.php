<?php

namespace Tests\Unit;

use App\Enums\QueueEntryStatus;
use App\Enums\SessionStatus;
use App\Enums\TableStatus;
use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\TableSession;
use App\Models\Tenant;
use App\Services\SeatingEngine;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SeatingEngineTest extends TestCase
{
    use RefreshDatabase;

    public function test_walk_in_when_free_table_fits(): void
    {
        [$tenant, $engine, $small, $large] = $this->engineWithTables();

        TenantContext::run($tenant, function () use ($engine, $tenant, $small) {
            $now = CarbonImmutable::parse('2026-12-03 12:00:00');
            $result = $engine->join($tenant, 2, now: $now);

            $this->assertSame('walk_in', $result['mode']);
            $this->assertSame($small->id, $result['entry']->assigned_table_id);
            $this->assertSame(QueueEntryStatus::Assigned, $result['entry']->status);
            $this->assertTrue($result['entry']->hold_expires_at->equalTo($now->addMinutes(3)));
        });
    }

    public function test_queues_when_all_busy_with_believable_wait_range(): void
    {
        $now = CarbonImmutable::parse('2026-12-03 12:00:00');
        [$tenant, $engine] = $this->engineWithBusyTable($now);

        TenantContext::run($tenant, function () use ($engine, $tenant, $now) {
            $result = $engine->join($tenant, 2, now: $now);

            $this->assertSame('queued', $result['mode']);
            $this->assertSame(QueueEntryStatus::Waiting, $result['entry']->status);
            // Just seated / ordering: prep+dine (+ cleaning buffer) ≈ 30–80.
            $min = (int) $result['entry']->estimated_wait_minutes_min;
            $max = (int) $result['entry']->estimated_wait_minutes_max;
            $this->assertGreaterThanOrEqual(30, $min);
            $this->assertLessThanOrEqual(85, $max);
            $this->assertGreaterThanOrEqual($min, $max); // max >= min (PHPUnit: actual >= expected)
        });
    }

    public function test_fifo_fairness_prevents_small_party_jumping(): void
    {
        [$tenant, $engine] = $this->engineWithTwoBusyTables();

        TenantContext::run($tenant, function () use ($engine, $tenant) {
            $now = CarbonImmutable::parse('2026-12-03 12:00:00');
            $largeParty = $engine->join($tenant, 6, now: $now);
            $this->assertSame('queued', $largeParty['mode']);
            $largeBest = $largeParty['entry']->assigned_table_id;

            $smallParty = $engine->join($tenant, 2, now: $now->addSecond());
            $this->assertSame('queued', $smallParty['mode']);

            // Small party must not steal the large party's only fitting soonest table when that
            // table is the older party's best pick.
            if ($largeBest) {
                $this->assertNotSame($largeBest, $smallParty['entry']->assigned_table_id);
            }
        });
    }

    public function test_hold_expiry_marks_no_show(): void
    {
        [$tenant, $engine, $table] = $this->engineWithTables();

        TenantContext::run($tenant, function () use ($engine, $tenant, $table) {
            $now = CarbonImmutable::parse('2026-12-03 12:00:00');
            $result = $engine->join($tenant, 2, now: $now);
            $entry = $result['entry'];

            $expired = $engine->expireHolds($now->addMinutes(5));
            $this->assertSame(1, $expired);
            $this->assertSame(QueueEntryStatus::NoShow, $entry->fresh()->status);

            // Table can be offered again after no-show.
            $again = $engine->join($tenant, 2, clientToken: (string) Str::uuid(), now: $now->addMinutes(6));
            $this->assertSame('walk_in', $again['mode']);
            $this->assertSame($table->id, $again['entry']->assigned_table_id);
        });
    }

    public function test_concurrent_joins_do_not_double_assign_same_table(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'one', 'is_active' => true]);
        $floor = Floor::factory()->create(['tenant_id' => $tenant->id]);
        $table = DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
            'capacity' => 4,
            'status' => TableStatus::Available,
        ]);
        $engine = app(SeatingEngine::class);

        TenantContext::run($tenant, function () use ($engine, $tenant, $table) {
            $first = $engine->join($tenant, 2, clientToken: (string) Str::uuid());
            $second = $engine->join($tenant, 2, clientToken: (string) Str::uuid());

            $this->assertSame('walk_in', $first['mode']);
            $this->assertSame($table->id, $first['entry']->assigned_table_id);
            // Soft hold keeps the only free table from a second walk-in.
            $this->assertSame('queued', $second['mode']);
            $this->assertNotSame($first['entry']->id, $second['entry']->id);
            $this->assertNotSame($table->id, $second['entry']->assigned_table_id);
        });
    }

    /**
     * @return array{0: Tenant, 1: SeatingEngine, 2: DiningTable, 3?: DiningTable}
     */
    protected function engineWithTables(): array
    {
        $tenant = Tenant::factory()->create(['slug' => 'blink', 'is_active' => true]);
        $floor = Floor::factory()->create(['tenant_id' => $tenant->id, 'sort_order' => 1]);
        $small = DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
            'capacity' => 2,
            'label' => 'T-2',
            'code' => 'T-2',
            'status' => TableStatus::Available,
        ]);
        $large = DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
            'capacity' => 8,
            'label' => 'T-8',
            'code' => 'T-8',
            'status' => TableStatus::Available,
        ]);

        return [$tenant, app(SeatingEngine::class), $small, $large];
    }

    /**
     * @return array{0: Tenant, 1: SeatingEngine, 2: DiningTable}
     */
    protected function engineWithBusyTable(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $tenant = Tenant::factory()->create(['slug' => 'busy', 'is_active' => true]);
        $floor = Floor::factory()->create(['tenant_id' => $tenant->id]);
        $table = DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
            'capacity' => 4,
            'status' => TableStatus::Occupied,
        ]);

        TableSession::factory()->forTable($table)->create([
            'status' => SessionStatus::Ordering,
            'first_order_at' => null,
            'food_delivered_at' => null,
            'opened_at' => $now,
            'seated_at' => $now,
            'estimated_free_at' => $now->addMinutes(70),
        ]);

        return [$tenant, app(SeatingEngine::class), $table];
    }

    /**
     * @return array{0: Tenant, 1: SeatingEngine}
     */
    protected function engineWithTwoBusyTables(): array
    {
        $tenant = Tenant::factory()->create(['slug' => 'fifo', 'is_active' => true]);
        $floor = Floor::factory()->create(['tenant_id' => $tenant->id]);

        $six = DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
            'capacity' => 6,
            'label' => 'A-6',
            'status' => TableStatus::Occupied,
        ]);
        $two = DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
            'capacity' => 2,
            'label' => 'B-2',
            'status' => TableStatus::Occupied,
        ]);

        TableSession::factory()->forTable($six)->create([
            'status' => SessionStatus::Dining,
            'food_delivered_at' => now()->subMinutes(2),
            'first_order_at' => now()->subMinutes(40),
            'estimated_free_at' => now()->addMinutes(33),
        ]);
        TableSession::factory()->forTable($two)->create([
            'status' => SessionStatus::Dining,
            'food_delivered_at' => now()->subMinutes(1),
            'first_order_at' => now()->subMinutes(40),
            'estimated_free_at' => now()->addMinutes(34),
        ]);

        return [$tenant, app(SeatingEngine::class)];
    }
}
