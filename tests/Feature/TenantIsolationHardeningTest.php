<?php

namespace Tests\Feature;

use App\Contracts\ActivityRecorder;
use App\Enums\UserRole;
use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TenantIsolationHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_lists_never_include_other_tenant_rows(): void
    {
        [$alpha, $alphaOwner, $alphaTable] = $this->seedRestaurant('iso-a', 'A-01');
        [$beta, $betaOwner, $betaTable] = $this->seedRestaurant('iso-b', 'B-01');

        TenantContext::run($alpha, function () use ($alpha) {
            app(ActivityRecorder::class)->record('table.created', null, [
                'tenant_id' => $alpha->id,
                'subject_label' => 'A-01',
            ]);
        });
        TenantContext::run($beta, function () use ($beta) {
            app(ActivityRecorder::class)->record('table.created', null, [
                'tenant_id' => $beta->id,
                'subject_label' => 'B-01',
            ]);
        });

        Sanctum::actingAs($alphaOwner);

        $tables = $this->withHeaders($this->tenantHeaders($alpha))
            ->getJson('/api/tenant/tables')
            ->assertOk()
            ->json('tables');

        $this->assertTrue(collect($tables)->every(fn ($row) => $row['id'] !== $betaTable->id));
        $this->assertTrue(collect($tables)->contains(fn ($row) => $row['id'] === $alphaTable->id));

        $activity = $this->withHeaders($this->tenantHeaders($alpha))
            ->getJson('/api/tenant/activity')
            ->assertOk()
            ->json('data');

        $this->assertTrue(collect($activity)->every(fn ($row) => ($row['tenant_id'] ?? null) === $alpha->id
            || ! array_key_exists('tenant_id', $row)));
        $this->assertFalse(collect($activity)->contains(fn ($row) => ($row['subject_label'] ?? null) === 'B-01'));
        $this->assertTrue(collect($activity)->contains(fn ($row) => ($row['subject_label'] ?? null) === 'A-01'));

        // Direct ID guess of the other restaurant's table
        $this->withHeaders($this->tenantHeaders($alpha))
            ->getJson('/api/tenant/tables/'.$betaTable->id.'/qr.svg')
            ->assertNotFound();
    }

    public function test_tenant_user_cannot_access_platform_activity(): void
    {
        [$tenant, $owner] = $this->seedRestaurant('iso-deny', 'T-1');
        Sanctum::actingAs($owner);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/platform/activity')
            ->assertForbidden();

        $this->withHeaders($this->tenantHeaders($tenant))
            ->get('/api/platform/activity/export.csv')
            ->assertForbidden();
    }

    public function test_platform_super_admin_can_see_all_tenant_activity(): void
    {
        [$alpha] = $this->seedRestaurant('iso-plat-a', 'PA-1');
        [$beta] = $this->seedRestaurant('iso-plat-b', 'PB-1');

        TenantContext::run($alpha, fn () => app(ActivityRecorder::class)->record('order.placed', null, [
            'tenant_id' => $alpha->id,
            'subject_label' => 'alpha-order',
        ]));
        TenantContext::run($beta, fn () => app(ActivityRecorder::class)->record('order.placed', null, [
            'tenant_id' => $beta->id,
            'subject_label' => 'beta-order',
        ]));

        $platform = User::factory()->platformSuperAdmin()->create();
        Sanctum::actingAs($platform);

        $all = $this->getJson('/api/platform/activity')
            ->assertOk()
            ->json('data');

        $labels = collect($all)->pluck('subject_label');
        $this->assertTrue($labels->contains('alpha-order'));
        $this->assertTrue($labels->contains('beta-order'));

        $filtered = $this->getJson('/api/platform/activity?tenant_id='.$alpha->id)
            ->assertOk()
            ->json('data');

        $this->assertTrue(collect($filtered)->every(fn ($row) => $row['tenant_id'] === $alpha->id));
        $this->assertFalse(collect($filtered)->contains(fn ($row) => $row['subject_label'] === 'beta-order'));
    }

    public function test_auth_me_rejects_other_tenant_header_for_staff(): void
    {
        [$alpha, $alphaOwner] = $this->seedRestaurant('iso-me-a', 'M-1');
        [$beta] = $this->seedRestaurant('iso-me-b', 'M-2');

        Sanctum::actingAs($alphaOwner);

        $this->withHeaders($this->tenantHeaders($beta))
            ->getJson('/api/auth/me')
            ->assertForbidden();

        $ok = $this->withHeaders($this->tenantHeaders($alpha))
            ->getJson('/api/auth/me')
            ->assertOk()
            ->json();

        $this->assertSame($alphaOwner->id, $ok['user']['id']);
        $this->assertSame($alpha->id, $ok['tenant']['id'] ?? null);
    }

    public function test_public_qr_scan_cannot_use_other_tenant_token(): void
    {
        [$alpha, , $alphaTable] = $this->seedRestaurant('iso-scan-a', 'S-1');
        [$beta] = $this->seedRestaurant('iso-scan-b', 'S-2');

        $this->withHeaders($this->tenantHeaders($beta))
            ->getJson('/api/public/tables/'.$alphaTable->qr_token)
            ->assertNotFound();

        $this->withHeaders($this->tenantHeaders($alpha))
            ->getJson('/api/public/tables/'.$alphaTable->qr_token)
            ->assertOk()
            ->assertJsonPath('table.label', 'S-1');
    }

    public function test_restaurant_qr_rejects_host_token_mismatch(): void
    {
        $alpha = Tenant::factory()->create([
            'slug' => 'iso-rq-a',
            'is_active' => true,
            'restaurant_qr_token' => (string) \Illuminate\Support\Str::uuid(),
        ]);
        $beta = Tenant::factory()->create([
            'slug' => 'iso-rq-b',
            'is_active' => true,
            'restaurant_qr_token' => (string) \Illuminate\Support\Str::uuid(),
        ]);

        $this->withHeaders($this->tenantHeaders($alpha))
            ->getJson('/api/public/restaurant/'.$beta->restaurant_qr_token)
            ->assertNotFound();

        $this->withHeaders($this->tenantHeaders($beta))
            ->getJson('/api/public/restaurant/'.$beta->restaurant_qr_token)
            ->assertOk()
            ->assertJsonPath('restaurant.slug', 'iso-rq-b');
    }

    /**
     * @return array{0: Tenant, 1: User, 2: DiningTable}
     */
    protected function seedRestaurant(string $slug, string $label): array
    {
        $tenant = Tenant::factory()->create([
            'slug' => $slug,
            'is_active' => true,
            'restaurant_qr_token' => (string) \Illuminate\Support\Str::uuid(),
        ]);
        $owner = User::factory()->superAdmin($tenant)->create([
            'is_active' => true,
        ]);
        $floor = Floor::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Main',
        ]);
        $table = DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'floor_id' => $floor->id,
            'label' => $label,
            'code' => $label,
        ]);

        return [$tenant, $owner, $table];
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
