<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\DiningTable;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TenancyHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_host_login_succeeds_for_matching_staff(): void
    {
        $tenant = Tenant::factory()->create([
            'slug' => 'blink',
            'is_active' => true,
        ]);

        $user = User::factory()->superAdmin($tenant)->create([
            'email' => 'owner@blink.test',
            'password' => 'password',
        ]);

        $response = $this
            ->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/auth/login', [
                'email' => $user->email,
                'password' => 'password',
            ]);

        $response->assertOk()
            ->assertJsonPath('user.email', 'owner@blink.test')
            ->assertJsonPath('user.role', UserRole::SuperAdmin->value)
            ->assertJsonPath('user.tenant_id', $tenant->id);
    }

    public function test_staff_cannot_read_another_tenant_by_changing_slug_header(): void
    {
        $blink = Tenant::factory()->create(['slug' => 'blink', 'is_active' => true]);
        $other = Tenant::factory()->create(['slug' => 'other', 'is_active' => true]);

        $blinkUser = User::factory()->superAdmin($blink)->create([
            'email' => 'blink@example.com',
        ]);

        Sanctum::actingAs($blinkUser);

        $response = $this
            ->withHeaders($this->tenantHeaders($other))
            ->getJson('/api/tenant/dashboard');

        $response->assertForbidden();
    }

    public function test_platform_super_admin_is_rejected_on_tenant_routes(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'blink', 'is_active' => true]);
        $platform = User::factory()->platformSuperAdmin()->create();

        Sanctum::actingAs($platform);

        $response = $this
            ->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/dashboard');

        $response->assertForbidden();
    }

    public function test_inactive_tenant_public_routes_return_423(): void
    {
        $tenant = Tenant::factory()->create([
            'slug' => 'closed',
            'is_active' => false,
        ]);

        $table = DiningTable::factory()->create([
            'tenant_id' => $tenant->id,
            'qr_token' => (string) Str::uuid(),
            'is_active' => true,
        ]);

        $response = $this
            ->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/public/tables/'.$table->qr_token);

        $response->assertStatus(423)
            ->assertJsonPath('code', 'tenant_inactive');
    }

    public function test_inactive_tenant_staff_routes_return_404(): void
    {
        $tenant = Tenant::factory()->create([
            'slug' => 'closed',
            'is_active' => false,
        ]);

        $user = User::factory()->superAdmin($tenant)->create();

        Sanctum::actingAs($user);

        $response = $this
            ->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/dashboard');

        $response->assertNotFound();
    }

    public function test_auth_me_exposes_full_address_not_stale_location_column(): void
    {
        $tenant = Tenant::factory()->create([
            'slug' => 'blink',
            'address_line_1' => '12 Main Street',
            'address_line_2' => 'Suite 4',
            'is_active' => true,
        ]);

        $response = $this
            ->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/auth/me');

        $response->assertOk()
            ->assertJsonPath('tenant.full_address', '12 Main Street, Suite 4')
            ->assertJsonPath('tenant.location', '12 Main Street, Suite 4')
            ->assertJsonPath('tenant.address_line_1', '12 Main Street');
    }

    public function test_kitchen_and_waiter_roles_are_roster_only_and_cannot_login(): void
    {
        $tenant = Tenant::factory()->create([
            'slug' => 'blink',
            'is_active' => true,
        ]);
        $owner = User::factory()->superAdmin($tenant)->create();

        Sanctum::actingAs($owner);

        $kitchen = $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/staff', [
                'full_name' => 'Kim Cook',
                'mobile_number' => '0300-1110001',
                'other_mobile_number' => '0300-1110099',
                'address' => '12 Service Lane, Block A, Islamabad',
                'cnic_number' => '35202-1234567-1',
                'role' => UserRole::Kitchen->value,
                'actor_password' => 'password',
            ])
            ->assertCreated()
            ->assertJsonPath('staff.role', UserRole::Kitchen->value)
            ->assertJsonPath('staff.full_name', 'Kim Cook')
            ->assertJsonPath('staff.can_sign_in', false)
            ->assertJsonPath('staff.email', null)
            ->json('staff');

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/staff', [
                'full_name' => 'Wes Serve',
                'email' => 'waiter@blink.test',
                'mobile_number' => '0300-1110002',
                'address' => 'Floor station desk, main dining hall',
                'cnic_number' => '35202-7654321-1',
                'role' => UserRole::Waiter->value,
                'actor_password' => 'password',
            ])
            ->assertCreated()
            ->assertJsonPath('staff.role', UserRole::Waiter->value)
            ->assertJsonPath('staff.can_sign_in', false);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/auth/login', [
                'email' => 'kitchen@blink.test',
                'password' => 'password',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $waiter = User::query()->where('email', 'waiter@blink.test')->firstOrFail();
        $waiter->forceFill(['password' => 'Password1!'])->save();

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/auth/login', [
                'email' => 'waiter@blink.test',
                'password' => 'Password1!',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        Sanctum::actingAs(User::query()->findOrFail($kitchen['id']));
        $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/tenant/dashboard')
            ->assertForbidden();
    }

    public function test_tenant_login_works_when_stateful_env_lists_only_central_domains(): void
    {
        $env = [
            'SANCTUM_STATEFUL_DOMAINS' => 'app.example.com,www.app.example.com',
            'TENANT_BASE_DOMAIN' => 'app.example.com',
        ];
        $original = [$_ENV, $_SERVER];

        try {
            $_ENV = [...$_ENV, ...$env];
            $_SERVER = [...$_SERVER, ...$env];
            config(['sanctum.stateful' => (require config_path('sanctum.php'))['stateful']]);
        } finally {
            [$_ENV, $_SERVER] = $original;
        }

        $tenant = Tenant::factory()->create(['slug' => 'stateful-test', 'is_active' => true]);
        User::factory()->superAdmin($tenant)->create([
            'email' => 'owner@example.com',
            'password' => 'password',
        ]);

        $this->withHeaders([
            'X-Tenant-Slug' => $tenant->slug,
            'Origin' => 'https://stateful-test.app.example.com',
            'Referer' => 'https://stateful-test.app.example.com/login',
        ])->postJson('/api/auth/login', [
            'email' => 'owner@example.com',
            'password' => 'password',
        ])->assertOk();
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
