<?php

namespace Tests\Feature;

use App\Http\Middleware\SecurityHeaders;
use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SecurityReleaseChecklistTest extends TestCase
{
    use RefreshDatabase;

    public function test_security_headers_are_present_on_api_responses(): void
    {
        $tenant = Tenant::factory()->create([
            'slug' => 'hdr',
            'is_active' => true,
            'restaurant_qr_token' => (string) Str::uuid(),
        ]);

        $response = $this
            ->withHeaders([
                'X-Tenant-Slug' => $tenant->slug,
                'Origin' => 'http://hdr.localhost:5173',
            ])
            ->getJson('/api/public/menu');

        $response->assertOk();
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->assertTrue(class_exists(SecurityHeaders::class));
    }

    public function test_invalid_qr_tokens_are_rejected(): void
    {
        $tenant = Tenant::factory()->create([
            'slug' => 'qr-bad',
            'is_active' => true,
            'restaurant_qr_token' => (string) Str::uuid(),
        ]);
        $headers = [
            'X-Tenant-Slug' => $tenant->slug,
            'Origin' => 'http://qr-bad.localhost:5173',
            'Referer' => 'http://qr-bad.localhost:5173/',
        ];

        $this->withHeaders($headers)
            ->getJson('/api/public/tables/not-a-uuid')
            ->assertStatus(422);

        $this->withHeaders($headers)
            ->getJson('/api/public/restaurant/not-a-uuid')
            ->assertStatus(422);
    }

    public function test_mass_assignment_ignores_unexpected_attributes_on_menu_item(): void
    {
        $tenant = Tenant::factory()->create([
            'slug' => 'mass',
            'is_active' => true,
            'restaurant_qr_token' => (string) Str::uuid(),
        ]);
        $floor = Floor::factory()->create(['tenant_id' => $tenant->id]);
        DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
            'qr_token' => (string) Str::uuid(),
        ]);
        $category = MenuCategory::query()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Mains',
            'sort_order' => 1,
            'is_active' => true,
        ]);
        $admin = User::factory()->admin($tenant)->create();
        Sanctum::actingAs($admin);

        $response = $this
            ->withHeaders([
                'X-Tenant-Slug' => $tenant->slug,
                'Origin' => 'http://mass.localhost:5173',
                'Referer' => 'http://mass.localhost:5173/',
            ])
            ->postJson('/api/tenant/menu/items', [
                'menu_category_id' => $category->id,
                'name' => 'Safe Dish',
                'price' => 100,
                'tenant_id' => (string) Str::uuid(),
                'is_available' => true,
            ]);

        $response->assertCreated();
        $item = MenuItem::query()->findOrFail($response->json('item.id'));
        $this->assertSame($tenant->id, $item->tenant_id);
        $this->assertSame('Safe Dish', $item->name);
    }

    public function test_debug_false_hides_exception_detail_shape(): void
    {
        config(['app.debug' => false]);

        $response = $this->getJson('/api/definitely-missing-'.Str::uuid());
        $response->assertNotFound();
        $json = $response->json() ?? [];
        $this->assertArrayNotHasKey('exception', $json);
        $this->assertArrayNotHasKey('trace', $json);
        $this->assertArrayNotHasKey('file', $json);
        $this->assertArrayNotHasKey('line', $json);
    }
}
