<?php

namespace Tests\Feature;

use App\Mail\StaffInviteMail;
use App\Models\StaffInvite;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantUrlBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StaffInviteTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_invites_manager_and_accept_sets_password_and_logs_in(): void
    {
        Mail::fake();
        $tenant = Tenant::factory()->create(['slug' => 'blink', 'is_active' => true]);
        $manager = User::factory()->manager($tenant)->create();

        Sanctum::actingAs($manager);
        $response = $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/staff', [
                'first_name' => 'Wai',
                'last_name' => 'Ter',
                'email' => 'floor@blink.test',
                'mobile_number' => '03001234567',
                'address' => 'Floor desk, main dining hall',
                'cnic_number' => '35202-1111111-1',
                'role' => 'manager',
                'send_invite' => true,
                'actor_password' => 'password',
            ])
            ->assertCreated();

        $staffId = $response->json('staff.id');
        $this->assertTrue($response->json('staff.must_change_password'));

        $plain = null;
        Mail::assertSent(StaffInviteMail::class, function (StaffInviteMail $mail) use ($tenant, &$plain) {
            $expected = app(TenantUrlBuilder::class)->baseUrl($tenant).'/accept-invite?token=';
            $query = parse_url($mail->inviteUrl, PHP_URL_QUERY);
            parse_str((string) $query, $parts);
            $plain = $parts['token'] ?? null;

            return str_contains($mail->inviteUrl, $expected)
                && $mail->tenant->is($tenant)
                && $mail->hasTo('floor@blink.test')
                && is_string($plain);
        });

        $this->assertNotNull($plain);
        $this->assertNotNull($staffId);

        // Drop Sanctum actingAs so accept-invite session auth is visible.
        $this->app['auth']->forgetGuards();

        $accept = $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/auth/accept-invite', [
                'token' => $plain,
                'password' => 'NewP@ssword123',
                'password_confirmation' => 'NewP@ssword123',
            ])
            ->assertOk();

        $this->assertSame('manager', $accept->json('user.role'));
        $this->assertFalse($accept->json('user.must_change_password'));

        $this->withHeaders($this->tenantHeaders($tenant))
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('user.email', 'floor@blink.test');

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/auth/accept-invite', [
                'token' => $plain,
                'password' => 'NewP@ssword123',
                'password_confirmation' => 'NewP@ssword123',
            ])
            ->assertUnprocessable();
    }

    public function test_invite_expiry_blocks_accept(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'blink', 'is_active' => true]);
        $waiter = User::factory()->manager($tenant)->create([
            'must_change_password' => true,
            'email_verified_at' => null,
        ]);

        $plain = Str::random(64);
        StaffInvite::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $waiter->id,
            'token_hash' => hash('sha256', $plain),
            'expires_at' => now()->subHour(),
        ]);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/auth/accept-invite', [
                'token' => $plain,
                'password' => 'NewP@ssword123',
                'password_confirmation' => 'NewP@ssword123',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['token']);
    }

    public function test_manager_cannot_create_or_invite_admin(): void
    {
        Mail::fake();
        $tenant = Tenant::factory()->create(['slug' => 'blink', 'is_active' => true]);
        $manager = User::factory()->manager($tenant)->create();

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/staff', [
                'first_name' => 'Ad',
                'last_name' => 'Min',
                'email' => 'admin@blink.test',
                'mobile_number' => '03001234567',
                'role' => 'admin',
                'send_invite' => true,
                'actor_password' => 'password',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['role']);

        Mail::assertNothingSent();
    }

    public function test_customer_role_cannot_be_created(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'blink', 'is_active' => true]);
        $admin = User::factory()->admin($tenant)->create();

        Sanctum::actingAs($admin);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/staff', [
                'first_name' => 'Cus',
                'last_name' => 'Tomer',
                'email' => 'customer@blink.test',
                'mobile_number' => '03001234567',
                'password' => 'P@ssword123',
                'password_confirmation' => 'P@ssword123',
                'role' => 'customer',
                'actor_password' => 'password',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['role']);
    }

    public function test_resend_and_revoke_invite(): void
    {
        Mail::fake();
        $tenant = Tenant::factory()->create(['slug' => 'blink', 'is_active' => true]);
        $manager = User::factory()->manager($tenant)->create();
        $waiter = User::factory()->manager($tenant)->create([
            'must_change_password' => true,
            'email_verified_at' => null,
        ]);

        Sanctum::actingAs($manager);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/staff/'.$waiter->id.'/invite/resend')
            ->assertOk();

        Mail::assertSent(StaffInviteMail::class);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/staff/'.$waiter->id.'/invite/revoke')
            ->assertOk()
            ->assertJsonPath('ok', true);
    }

    public function test_staff_mutations_require_correct_actor_password(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'blink', 'is_active' => true]);
        $owner = User::factory()->superAdmin($tenant)->create();
        $staff = User::factory()->manager($tenant)->create([
            'email' => 'peer@blink.test',
            'first_name' => 'Peer',
            'last_name' => 'Manager',
            'mobile_number' => '03009998877',
            'address' => 'Side office near kitchen pass',
            'cnic_number' => '35202-9998887-1',
        ]);

        Sanctum::actingAs($owner);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/staff', [
                'full_name' => 'New Hire',
                'mobile_number' => '03001112233',
                'address' => 'Host stand, entrance lobby',
                'cnic_number' => '35202-1112223-1',
                'role' => 'manager',
                'email' => 'newhire@blink.test',
                'password' => 'P@ssword123',
                'password_confirmation' => 'P@ssword123',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['actor_password']);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/tenant/staff', [
                'full_name' => 'New Hire',
                'mobile_number' => '03001112233',
                'address' => 'Host stand, entrance lobby',
                'cnic_number' => '35202-1112223-1',
                'role' => 'manager',
                'email' => 'newhire@blink.test',
                'password' => 'P@ssword123',
                'password_confirmation' => 'P@ssword123',
                'actor_password' => 'wrong-password',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['actor_password']);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->patchJson('/api/tenant/staff/'.$staff->id, [
                'full_name' => 'Peer Updated',
                'actor_password' => 'wrong-password',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['actor_password']);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->patchJson('/api/tenant/staff/'.$staff->id, [
                'full_name' => 'Peer Updated',
                'actor_password' => 'password',
            ])
            ->assertOk()
            ->assertJsonPath('staff.full_name', 'Peer Updated');

        $this->withHeaders($this->tenantHeaders($tenant))
            ->deleteJson('/api/tenant/staff/'.$staff->id, [
                'actor_password' => 'wrong-password',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['actor_password']);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->patchJson('/api/tenant/staff/'.$staff->id, [
                'is_active' => false,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['actor_password']);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->patchJson('/api/tenant/staff/'.$staff->id, [
                'is_active' => false,
                'actor_password' => 'wrong-password',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['actor_password']);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->patchJson('/api/tenant/staff/'.$staff->id, [
                'is_active' => false,
                'actor_password' => 'password',
            ])
            ->assertOk()
            ->assertJsonPath('staff.is_active', false);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->deleteJson('/api/tenant/staff/'.$staff->id, [
                'actor_password' => 'password',
            ])
            ->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $staff->id]);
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
