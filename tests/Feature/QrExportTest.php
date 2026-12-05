<?php

namespace Tests\Feature;

use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\Tenant;
use App\Models\User;
use App\Services\QrCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class QrExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_download_table_svg_and_pdf(): void
    {
        [$tenant, $manager, $table] = $this->managerWithTable();

        Sanctum::actingAs($manager);

        $svg = $this->withHeaders($this->tenantHeaders($tenant))
            ->get('/api/tenant/tables/'.$table->id.'/qr.svg');

        $svg->assertOk();
        $this->assertStringContainsString('image/svg+xml', (string) $svg->headers->get('Content-Type'));
        $this->assertStringContainsString('<svg', $svg->getContent());

        $pdf = $this->withHeaders($this->tenantHeaders($tenant))
            ->get('/api/tenant/tables/'.$table->id.'/qr.pdf');

        $pdf->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdf->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', (string) $pdf->headers->get('Content-Disposition'));
    }

    public function test_cross_tenant_table_qr_is_not_found(): void
    {
        $blink = Tenant::factory()->create(['slug' => 'blink']);
        $other = Tenant::factory()->create(['slug' => 'other']);
        $manager = User::factory()->manager($blink)->create();
        $otherFloor = Floor::factory()->create(['tenant_id' => $other->id]);
        $otherTable = DiningTable::factory()->create([
            'tenant_id' => $other->id,
            'floor_id' => $otherFloor->id,
        ]);

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($blink))
            ->get('/api/tenant/tables/'.$otherTable->id.'/qr.svg')
            ->assertNotFound();
    }

    public function test_qr_payload_matches_url_builder(): void
    {
        [$tenant, $manager, $table] = $this->managerWithTable();
        $service = app(QrCodeService::class);

        $result = $service->forTable($table);
        $this->assertSame($service->tablePayload($table), $result['payload']);
        $this->assertStringEndsWith('/t/'.$table->qr_token, $result['payload']);
        $this->assertStringContainsString('<svg', $result['svg']);
        $this->assertStringStartsWith('data:image/png;base64,', $result['data_uri']);
        $this->assertNotFalse(base64_decode(substr($result['data_uri'], strlen('data:image/png;base64,')), true));

        $restaurant = $service->forRestaurant($tenant);
        $this->assertSame($service->restaurantPayload($tenant), $restaurant['payload']);
        $this->assertStringEndsWith('/r/'.$tenant->restaurant_qr_token, $restaurant['payload']);
        $this->assertStringStartsWith('data:image/png;base64,', $restaurant['data_uri']);
    }

    public function test_batch_pdf_filename_and_restaurant_regenerate(): void
    {
        [$tenant, $manager, $table] = $this->managerWithTable();
        $floor = $table->floor;
        Sanctum::actingAs($manager);

        $batch = $this->withHeaders($this->tenantHeaders($tenant))
            ->get('/api/tenant/qr/tables.pdf?floor_id='.$floor->id.'&layout=grid');

        $batch->assertOk();
        $disposition = (string) $batch->headers->get('Content-Disposition');
        $this->assertStringContainsString('application/pdf', (string) $batch->headers->get('Content-Type'));
        $this->assertMatchesRegularExpression('/blink-.*-tables\.pdf/i', $disposition);

        $before = $tenant->restaurant_qr_token;

        $regen = $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/qr/restaurant/regenerate');

        $regen->assertOk()
            ->assertJsonStructure(['restaurant_qr_token', 'restaurant_qr_url']);

        $this->assertNotSame($before, $regen->json('restaurant_qr_token'));
        $this->assertStringContainsString('/r/', (string) $regen->json('restaurant_qr_url'));

        $poster = $this->withHeaders($this->tenantHeaders($tenant))
            ->get('/api/tenant/qr/restaurant.pdf');
        $poster->assertOk();
        $this->assertStringContainsString('blink-restaurant-qr.pdf', (string) $poster->headers->get('Content-Disposition'));
    }

    public function test_manager_can_read_restaurant_qr_meta_and_svg(): void
    {
        [$tenant, $manager] = $this->managerContext();
        Sanctum::actingAs($manager);

        $meta = $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/qr/restaurant');

        $meta->assertOk()
            ->assertJsonStructure(['restaurant_qr_token', 'restaurant_qr_url']);
        $this->assertSame($tenant->restaurant_qr_token, $meta->json('restaurant_qr_token'));
        $this->assertStringContainsString('/r/', (string) $meta->json('restaurant_qr_url'));

        $svg = $this->withHeaders($this->tenantHeaders($tenant))
            ->get('/api/tenant/qr/restaurant.svg');

        $svg->assertOk();
        $this->assertStringContainsString('image/svg+xml', (string) $svg->headers->get('Content-Type'));
        $this->assertStringContainsString('<svg', $svg->getContent());
    }

    public function test_batch_of_one_hundred_tables_renders_under_ten_seconds(): void
    {
        [$tenant, $manager] = $this->managerContext();
        $floor = Floor::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Hall']);

        DiningTable::factory()->count(100)->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
        ]);

        Sanctum::actingAs($manager);

        $started = microtime(true);
        $response = $this->withHeaders($this->tenantHeaders($tenant))
            ->get('/api/tenant/qr/tables.pdf?floor_id='.$floor->id);
        $elapsed = microtime(true) - $started;

        $response->assertOk();
        $this->assertLessThan(10, $elapsed, "Batch PDF took {$elapsed}s");
    }

    /**
     * @return array{0: Tenant, 1: User, 2: DiningTable}
     */
    protected function managerWithTable(): array
    {
        [$tenant, $manager] = $this->managerContext();
        $floor = Floor::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Ground Floor',
        ]);
        $table = DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
            'label' => 'T-1',
            'code' => 'T-1',
            'qr_token' => (string) Str::uuid(),
        ]);

        return [$tenant, $manager, $table];
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    protected function managerContext(): array
    {
        $tenant = Tenant::factory()->create([
            'slug' => 'blink',
            'is_active' => true,
            'restaurant_qr_token' => (string) Str::uuid(),
        ]);
        $manager = User::factory()->manager($tenant)->create();

        return [$tenant, $manager];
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
