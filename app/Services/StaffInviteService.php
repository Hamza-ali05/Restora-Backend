<?php

namespace App\Services;

use App\Contracts\ActivityRecorder;
use App\Mail\StaffInviteMail;
use App\Models\StaffInvite;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StaffInviteService
{
    public function __construct(
        protected TenantUrlBuilder $urls,
        protected ActivityRecorder $activity,
    ) {}

    /**
     * @return array{invite: StaffInvite, plain_token: string}
     */
    public function issueAndSend(User $user, bool $resend = false): array
    {
        $tenant = TenantContext::tenant() ?? Tenant::query()->findOrFail($user->tenant_id);

        return DB::transaction(function () use ($user, $tenant, $resend) {
            $this->revokeOpenInvites($user);

            $plain = Str::random(64);
            $invite = StaffInvite::query()->create([
                'tenant_id' => $user->tenant_id,
                'user_id' => $user->id,
                'token_hash' => hash('sha256', $plain),
                'expires_at' => now()->addHours(48),
            ]);

            $url = $this->urls->acceptInviteUrl($tenant, $plain);
            Mail::to($user->email)->send(new StaffInviteMail($tenant, $user, $url));

            $this->activity->record(
                $resend ? 'staff.invite_resent' : 'staff.invite_sent',
                $user,
                ['invite_id' => $invite->id, 'expires_at' => $invite->expires_at?->toIso8601String()],
            );

            return ['invite' => $invite, 'plain_token' => $plain];
        });
    }

    public function resend(User $user): StaffInvite
    {
        $this->assertManagedInvitee($user);

        return $this->issueAndSend($user, resend: true)['invite'];
    }

    public function revoke(User $user): int
    {
        $this->assertManagedInvitee($user);

        $count = $this->revokeOpenInvites($user);

        if ($count > 0) {
            $this->activity->record('staff.invite_revoked', $user, ['revoked_count' => $count]);
        }

        return $count;
    }

    public function accept(string $plainToken, string $password): User
    {
        $hash = hash('sha256', $plainToken);

        /** @var StaffInvite|null $invite */
        $invite = StaffInvite::query()
            ->withoutGlobalScopes()
            ->where('token_hash', $hash)
            ->first();

        if (! $invite) {
            throw ValidationException::withMessages([
                'token' => ['This invite link is invalid.'],
            ]);
        }

        if ($invite->isAccepted()) {
            throw ValidationException::withMessages([
                'token' => ['This invite has already been used.'],
            ]);
        }

        if ($invite->isExpired()) {
            throw ValidationException::withMessages([
                'token' => ['This invite has expired. Ask your manager to resend it.'],
            ]);
        }

        return DB::transaction(function () use ($invite, $password) {
            /** @var User $user */
            $user = User::query()->withoutGlobalScopes()->findOrFail($invite->user_id);

            $user->forceFill([
                'password' => $password,
                'email_verified_at' => now(),
                'must_change_password' => false,
                'is_active' => true,
            ])->save();

            $invite->forceFill(['accepted_at' => now()])->save();

            $this->activity->record('staff.invite_accepted', $user, [
                'invite_id' => $invite->id,
                'tenant_id' => $user->tenant_id,
            ]);

            Auth::guard('web')->login($user, remember: true);
            request()->session()->regenerate();

            return $user->fresh();
        });
    }

    protected function revokeOpenInvites(User $user): int
    {
        return StaffInvite::query()
            ->where('user_id', $user->id)
            ->whereNull('accepted_at')
            ->where('expires_at', '>', now())
            ->update(['expires_at' => now()->subSecond()]);
    }

    protected function assertManagedInvitee(User $user): void
    {
        if ($user->tenant_id !== TenantContext::id()) {
            abort(404);
        }
    }
}
