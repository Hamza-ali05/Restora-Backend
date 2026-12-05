<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Mail\ResetPasswordMail;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PasswordResetService
{
    public function __construct(
        protected TenantUrlBuilder $urls,
        protected SessionRevoker $sessions,
    ) {}

    public function sendResetLink(string $email): void
    {
        $tenant = TenantContext::tenant();
        $user = $this->findEligibleUser($email, $tenant);

        if (! $user) {
            return;
        }

        $token = Password::broker()->createToken($user);
        $url = $tenant
            ? $this->urls->resetPasswordUrl($tenant, $token, $user->email)
            : $this->urls->platformResetPasswordUrl($token, $user->email);

        Mail::to($user->email)->send(new ResetPasswordMail($user, $url, $tenant));
    }

    public function reset(string $email, string $token, string $password): User
    {
        $tenant = TenantContext::tenant();
        $eligible = $this->findEligibleUser($email, $tenant);

        if (! $eligible) {
            throw ValidationException::withMessages([
                'email' => ['This password reset token is invalid.'],
            ]);
        }

        $status = Password::broker()->reset(
            [
                'email' => $email,
                'token' => $token,
                'password' => $password,
                'password_confirmation' => $password,
            ],
            function (User $user, string $password) use ($eligible) {
                if ($user->id !== $eligible->id) {
                    throw ValidationException::withMessages([
                        'email' => ['This password reset token is invalid.'],
                    ]);
                }

                $user->forceFill([
                    'password' => $password,
                    'must_change_password' => false,
                    'remember_token' => Str::random(60),
                ])->save();

                $this->sessions->revokeAll($user);

                event(new PasswordReset($user));
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'email' => [__($status)],
            ]);
        }

        return $eligible->fresh();
    }

    protected function findEligibleUser(string $email, ?Tenant $tenant): ?User
    {
        $query = User::query()->withoutGlobalScopes()->where('email', $email);

        if ($tenant) {
            $query->where('tenant_id', $tenant->id)
                ->where('role', '!=', UserRole::PlatformSuperAdmin->value);
        } else {
            $query->whereNull('tenant_id')
                ->where('role', UserRole::PlatformSuperAdmin->value);
        }

        /** @var User|null $user */
        $user = $query->first();

        if (! $user || ! $user->is_active) {
            return null;
        }

        return $user;
    }
}
