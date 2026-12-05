<?php

namespace Tests\Feature\Activity;

use App\Contracts\ActivityRecorder;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\TestCase;

class ActivityLoggingTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_success_and_failure_are_logged_without_password(): void
    {
        $tenant = $this->makeTenant('act-auth');
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => UserRole::SuperAdmin,
            'email' => 'owner@act.test',
            'password' => 'secret-pass',
            'is_active' => true,
        ]);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/auth/login', [
                'email' => 'owner@act.test',
                'password' => 'wrong',
            ])
            ->assertStatus(422);

        $failed = ActivityLog::query()->where('action', 'auth.failed')->latest('created_at')->first();
        $this->assertNotNull($failed);
        $this->assertStringNotContainsString('wrong', json_encode($failed->properties ?? []));
        $this->assertArrayNotHasKey('password', $failed->properties ?? []);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/auth/login', [
                'email' => 'owner@act.test',
                'password' => 'secret-pass',
            ])
            ->assertOk();

        $this->assertTrue(
            ActivityLog::query()
                ->where('action', 'auth.login')
                ->where('actor_id', $user->id)
                ->exists()
        );
    }

    public function test_recorder_redacts_sensitive_keys(): void
    {
        $tenant = $this->makeTenant('act-redact');
        TenantContext::set($tenant);

        app(ActivityRecorder::class)->record('staff.created', null, [
            'tenant_id' => $tenant->id,
            'password' => 'should-not-store',
            'invite_token' => 'abc',
            'guest_token' => 'g',
            'note' => 'ok',
        ]);

        $log = ActivityLog::query()->where('action', 'staff.created')->first();
        $this->assertNotNull($log);
        $this->assertSame('[redacted]', $log->properties['password'] ?? null);
        $this->assertSame('[redacted]', $log->properties['invite_token'] ?? null);
        $this->assertSame('[redacted]', $log->properties['guest_token'] ?? null);
        $this->assertSame('ok', $log->properties['note'] ?? null);

        TenantContext::clear();
    }

    public function test_activity_log_is_append_only(): void
    {
        $tenant = $this->makeTenant('act-append');
        TenantContext::set($tenant);
        app(ActivityRecorder::class)->record('table.status_changed', null, [
            'tenant_id' => $tenant->id,
            'subject_label' => 'T1',
        ]);
        $log = ActivityLog::query()->firstOrFail();

        $this->expectException(LogicException::class);
        $log->forceFill(['action' => 'hacked'])->save();
    }

    public function test_admin_cannot_see_auth_events_but_super_admin_can(): void
    {
        $tenant = $this->makeTenant('act-vis');
        TenantContext::run($tenant, function () use ($tenant) {
            app(ActivityRecorder::class)->record('auth.login', null, [
                'tenant_id' => $tenant->id,
                'actor_name' => 'Boss',
            ]);
            app(ActivityRecorder::class)->record('order.confirmed', null, [
                'tenant_id' => $tenant->id,
                'subject_label' => 'ORD-1',
            ]);
        });

        $admin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => UserRole::Admin,
            'is_active' => true,
        ]);
        Sanctum::actingAs($admin);
        $adminList = $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/activity')
            ->assertOk()
            ->json('data');
        $this->assertFalse(collect($adminList)->contains(fn ($r) => $r['action'] === 'auth.login'));
        $this->assertTrue(collect($adminList)->contains(fn ($r) => $r['action'] === 'order.confirmed'));

        $owner = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => UserRole::SuperAdmin,
            'is_active' => true,
        ]);
        Sanctum::actingAs($owner);
        $ownerList = $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/activity')
            ->assertOk()
            ->json('data');
        $this->assertTrue(collect($ownerList)->contains(fn ($r) => $r['action'] === 'auth.login'));
    }

    public function test_cross_tenant_activity_show_is_not_found(): void
    {
        $alpha = $this->makeTenant('act-a');
        $beta = $this->makeTenant('act-b');
        TenantContext::run($alpha, function () use ($alpha) {
            app(ActivityRecorder::class)->record('order.ready', null, [
                'tenant_id' => $alpha->id,
                'subject_label' => 'secret',
            ]);
        });
        $log = ActivityLog::query()->where('tenant_id', $alpha->id)->firstOrFail();

        $user = User::factory()->create([
            'tenant_id' => $beta->id,
            'role' => UserRole::SuperAdmin,
            'is_active' => true,
        ]);
        Sanctum::actingAs($user);

        $this->withHeaders($this->tenantHeaders($beta))
            ->getJson('/api/tenant/activity/'.$log->id)
            ->assertNotFound();
    }

    public function test_platform_activity_filters_by_tenant(): void
    {
        $alpha = $this->makeTenant('plat-a');
        $beta = $this->makeTenant('plat-b');
        TenantContext::run($alpha, fn () => app(ActivityRecorder::class)->record('order.placed', null, [
            'tenant_id' => $alpha->id,
        ]));
        TenantContext::run($beta, fn () => app(ActivityRecorder::class)->record('order.placed', null, [
            'tenant_id' => $beta->id,
        ]));

        $platform = User::factory()->create([
            'tenant_id' => null,
            'role' => UserRole::PlatformSuperAdmin,
            'is_active' => true,
        ]);
        Sanctum::actingAs($platform);

        $data = $this->getJson('/api/platform/activity?tenant_id='.$alpha->id)
            ->assertOk()
            ->json('data');

        $this->assertNotEmpty($data);
        $this->assertTrue(collect($data)->every(fn ($r) => $r['tenant_id'] === $alpha->id));
    }

    public function test_export_forbidden_for_manager_allowed_for_super_admin(): void
    {
        $tenant = $this->makeTenant('act-export');
        $manager = User::factory()->manager($tenant)->create();
        Sanctum::actingAs($manager);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->get('/api/tenant/activity/export.csv?from='.now()->toDateString().'&to='.now()->toDateString())
            ->assertForbidden();

        $owner = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => UserRole::SuperAdmin,
            'is_active' => true,
        ]);
        Sanctum::actingAs($owner);
        TenantContext::run($tenant, fn () => app(ActivityRecorder::class)->record('order.confirmed', null, [
            'tenant_id' => $tenant->id,
        ]));

        $this->withHeaders($this->tenantHeaders($tenant))
            ->get('/api/tenant/activity/export.csv?from='.now()->subDay()->toDateString().'&to='.now()->toDateString())
            ->assertOk();
    }

    public function test_prune_keeps_recent_security_deletes_old_info(): void
    {
        $tenant = $this->makeTenant('act-prune');
        TenantContext::set($tenant);

        $oldInfo = ActivityLog::query()->create([
            'tenant_id' => $tenant->id,
            'action' => 'order.ready',
            'severity' => 'info',
            'created_at' => now()->subDays(200),
        ]);
        $oldSecurity = ActivityLog::query()->create([
            'tenant_id' => $tenant->id,
            'action' => 'auth.login',
            'severity' => 'info',
            'created_at' => now()->subDays(200),
        ]);
        $ancientSecurity = ActivityLog::query()->create([
            'tenant_id' => $tenant->id,
            'action' => 'auth.failed',
            'severity' => 'warning',
            'created_at' => now()->subDays(400),
        ]);

        // Bypass append-only for fixture timestamps already set via create.
        $this->artisan('activity:prune')->assertSuccessful();

        $this->assertNull(ActivityLog::query()->find($oldInfo->id));
        $this->assertNotNull(ActivityLog::query()->find($oldSecurity->id));
        $this->assertNull(ActivityLog::query()->find($ancientSecurity->id));

        TenantContext::clear();
    }

    public function test_platform_dashboard_has_no_decorative_constants(): void
    {
        $platform = User::factory()->create([
            'tenant_id' => null,
            'role' => UserRole::PlatformSuperAdmin,
            'is_active' => true,
        ]);
        Sanctum::actingAs($platform);

        $payload = $this->getJson('/api/platform/dashboard')
            ->assertOk()
            ->json();

        $this->assertNull($payload['stats']['avg_latency_ms']);
        $this->assertNull($payload['stats']['gateway_status']);
        $this->assertArrayHasKey('activity_last_24h', $payload['stats']);
        $infra = collect($payload['infrastructure']);
        $this->assertFalse($infra->contains(fn ($c) => str_contains((string) ($c['detail'] ?? ''), '458ms')));
        $this->assertFalse($infra->contains(fn ($c) => ($c['key'] ?? '') === 'bulk_ops' && ($c['status'] ?? '') === 'Idle'));
    }

    public function test_page_pagination_is_stable(): void
    {
        $tenant = $this->makeTenant('act-page');
        TenantContext::run($tenant, function () use ($tenant) {
            for ($i = 0; $i < 5; $i++) {
                app(ActivityRecorder::class)->record('order.confirmed', null, [
                    'tenant_id' => $tenant->id,
                    'subject_label' => 'O'.$i,
                ]);
            }
        });

        $owner = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => UserRole::SuperAdmin,
            'is_active' => true,
        ]);
        Sanctum::actingAs($owner);

        $first = $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/activity?per_page=2&page=1')
            ->assertOk()
            ->json();

        $this->assertCount(2, $first['data']);
        $this->assertSame(1, $first['current_page']);
        $this->assertGreaterThanOrEqual(3, $first['last_page']);
        $this->assertSame(5, $first['total']);

        $second = $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/activity?per_page=2&page=2')
            ->assertOk()
            ->json();

        $this->assertSame(2, $second['current_page']);
        $ids = array_merge(array_column($first['data'], 'id'), array_column($second['data'], 'id'));
        $this->assertSame(count($ids), count(array_unique($ids)));
    }

    protected function makeTenant(string $slug): Tenant
    {
        return Tenant::factory()->create([
            'slug' => $slug,
            'is_active' => true,
            'restaurant_qr_token' => (string) Str::uuid(),
        ]);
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
