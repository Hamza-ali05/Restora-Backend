<?php

namespace Tests\Feature;

use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TableMergeTest extends TestCase
{
    use RefreshDatabase;

    public function test_merge_suspends_secondary_qr_and_raises_primary_capacity(): void
    {
        [$tenant, $manager, $primary, $secondary] = $this->managerWithTwoTables();

        Sanctum::actingAs($manager);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/tables/merge', [
                'primary_table_id' => $primary->id,
                'secondary_table_id' => $secondary->id,
            ])
            ->assertOk()
            ->assertJsonPath('table.effective_capacity', $primary->capacity + $secondary->capacity)
            ->assertJsonPath('secondary.qr_suspended', true)
            ->assertJsonPath('secondary.merged_into_table_id', $primary->id);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/public/tables/'.$secondary->qr_token)
            ->assertStatus(422)
            ->assertJsonPath('qr_suspended', true);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/public/tables/'.$primary->qr_token)
            ->assertOk()
            ->assertJsonPath('table.capacity', $primary->capacity + $secondary->capacity);
    }

    public function test_unmerge_restores_secondary_qr(): void
    {
        [$tenant, $manager, $primary, $secondary] = $this->managerWithTwoTables();

        Sanctum::actingAs($manager);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/tables/merge', [
                'primary_table_id' => $primary->id,
                'secondary_table_id' => $secondary->id,
            ])
            ->assertOk();

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/tables/'.$secondary->id.'/unmerge')
            ->assertOk()
            ->assertJsonPath('table.qr_suspended', false)
            ->assertJsonPath('table.merged_into_table_id', null);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/public/tables/'.$secondary->qr_token)
            ->assertOk();
    }

    /**
     * @return array{0: Tenant, 1: User, 2: DiningTable, 3: DiningTable}
     */
    protected function managerWithTwoTables(): array
    {
        $tenant = Tenant::factory()->create(['slug' => 'blink', 'is_active' => true]);
        $manager = User::factory()->manager($tenant)->create();
        $floor = Floor::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Ground']);
        $primary = DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
            'label' => 'T-01',
            'capacity' => 4,
        ]);
        $secondary = DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
            'label' => 'T-02',
            'capacity' => 4,
        ]);

        return [$tenant, $manager, $primary, $secondary];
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
