<?php

namespace Tests\Feature;

use App\Mail\ResetPasswordMail;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantUrlBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_forgot_sends_mail_with_tenant_url(): void
    {
        Mail::fake();
        $tenant = Tenant::factory()->create(['slug' => 'blink', 'is_active' => true]);
        $waiter = User::factory()->manager($tenant)->create([
            'email' => 'waiter@blink.test',
        ]);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/auth/forgot-password', ['email' => $waiter->email])
            ->assertOk();

        Mail::assertSent(ResetPasswordMail::class, function (ResetPasswordMail $mail) use ($tenant, $waiter) {
            $prefix = app(TenantUrlBuilder::class)->baseUrl($tenant).'/reset-password?';

            return $mail->hasTo($waiter->email)
                && $mail->tenant?->is($tenant)
                && str_starts_with($mail->resetUrl, $prefix);
        });
    }

    public function test_cross_tenant_forgot_does_not_email_other_tenant_user(): void
    {
        Mail::fake();
        $blink = Tenant::factory()->create(['slug' => 'blink', 'is_active' => true]);
        $other = Tenant::factory()->create(['slug' => 'other', 'is_active' => true]);
        $waiter = User::factory()->manager($blink)->create(['email' => 'shared@test.com']);

        $this->withHeaders($this->tenantHeaders($other))
            ->postJson('/api/auth/forgot-password', ['email' => $waiter->email])
            ->assertOk();

        Mail::assertNothingSent();
    }

    public function test_reset_password_works_for_matching_tenant(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'blink', 'is_active' => true]);
        $waiter = User::factory()->manager($tenant)->create([
            'email' => 'waiter@blink.test',
            'password' => Hash::make('OldP@ssword1'),
        ]);

        $token = Password::broker()->createToken($waiter);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/auth/reset-password', [
                'email' => $waiter->email,
                'token' => $token,
                'password' => 'BrandNewP@ss1',
                'password_confirmation' => 'BrandNewP@ss1',
            ])
            ->assertOk();

        $this->assertTrue(Hash::check('BrandNewP@ss1', $waiter->fresh()->password));
    }

    public function test_platform_forgot_only_for_platform_super_admin(): void
    {
        Mail::fake();
        $tenant = Tenant::factory()->create(['slug' => 'blink', 'is_active' => true]);
        User::factory()->manager($tenant)->create(['email' => 'waiter@blink.test']);
        $platform = User::factory()->platformSuperAdmin()->create([
            'email' => 'nex@restora.test',
        ]);

        $this->postJson('/api/auth/forgot-password', ['email' => 'waiter@blink.test'])
            ->assertOk();
        Mail::assertNothingSent();

        $this->postJson('/api/auth/forgot-password', ['email' => $platform->email])
            ->assertOk();

        Mail::assertSent(ResetPasswordMail::class, function (ResetPasswordMail $mail) use ($platform) {
            return $mail->hasTo($platform->email)
                && $mail->tenant === null
                && str_contains($mail->resetUrl, '/reset-password?');
        });
    }

    public function test_login_is_throttled_per_email_ip_tenant(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'blink', 'is_active' => true]);
        User::factory()->manager($tenant)->create([
            'email' => 'waiter@blink.test',
            'password' => Hash::make('P@ssword123'),
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->withHeaders($this->tenantHeaders($tenant))
                ->postJson('/api/auth/login', [
                    'email' => 'waiter@blink.test',
                    'password' => 'wrong-password',
                ])
                ->assertUnprocessable();
        }

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/auth/login', [
                'email' => 'waiter@blink.test',
                'password' => 'wrong-password',
            ])
            ->assertStatus(429);
    }

    public function test_profile_password_change_requires_current_password(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'blink', 'is_active' => true]);
        $user = User::factory()->manager($tenant)->create([
            'password' => Hash::make('OldP@ssword1'),
        ]);

        Sanctum::actingAs($user);
        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/profile', [
                'password' => 'NewP@ssword1',
                'password_confirmation' => 'NewP@ssword1',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['current_password']);

        $this->withHeaders($this->tenantHeaders($tenant))
            ->postJson('/api/profile', [
                'current_password' => 'OldP@ssword1',
                'password' => 'NewP@ssword1',
                'password_confirmation' => 'NewP@ssword1',
            ])
            ->assertOk();

        $this->assertTrue(Hash::check('NewP@ssword1', $user->fresh()->password));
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
