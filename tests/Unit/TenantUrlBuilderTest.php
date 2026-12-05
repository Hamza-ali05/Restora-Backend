<?php

namespace Tests\Unit;

use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\Tenant;
use App\Services\TenantUrlBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantUrlBuilderTest extends TestCase
{
    use RefreshDatabase;

    public function test_builds_local_table_and_restaurant_urls(): void
    {
        config([
            'tenancy.local_tenant_base_domain' => 'localhost',
            'tenancy.tenant_base_domain' => 'restora.com',
            'app.env' => 'local',
        ]);
        putenv('FRONTEND_PORT=5173');

        $tenant = Tenant::factory()->create([
            'slug' => 'blink',
            'restaurant_qr_token' => '11111111-1111-1111-1111-111111111111',
        ]);
        $floor = Floor::factory()->create(['tenant_id' => $tenant->id]);
        $table = DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
            'qr_token' => '22222222-2222-2222-2222-222222222222',
        ]);

        $builder = app(TenantUrlBuilder::class);

        $this->assertSame(
            'http://blink.localhost:5173',
            $builder->baseUrl($tenant)
        );
        $this->assertSame(
            'http://blink.localhost:5173/t/22222222-2222-2222-2222-222222222222',
            $builder->tableScanUrl($table)
        );
        $this->assertSame(
            'http://blink.localhost:5173/r/11111111-1111-1111-1111-111111111111',
            $builder->restaurantQrUrl($tenant)
        );
    }

    public function test_builds_production_style_urls(): void
    {
        config([
            'tenancy.local_tenant_base_domain' => 'localhost',
            'tenancy.tenant_base_domain' => 'restora.com',
        ]);

        $tenant = Tenant::factory()->create([
            'slug' => 'blink',
            'restaurant_qr_token' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa',
        ]);
        $floor = Floor::factory()->create(['tenant_id' => $tenant->id]);
        $table = DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
            'qr_token' => 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb',
        ]);

        $builder = \Mockery::mock(TenantUrlBuilder::class)->makePartial();
        $builder->shouldReceive('usesLocalTenantHosts')->andReturn(false);

        $this->assertSame('https://blink.restora.com', $builder->baseUrl($tenant));
        $this->assertSame(
            'https://blink.restora.com/t/bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb',
            $builder->tableScanUrl($table)
        );
        $this->assertSame(
            'https://blink.restora.com/r/aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa',
            $builder->restaurantQrUrl($tenant)
        );
    }
}
