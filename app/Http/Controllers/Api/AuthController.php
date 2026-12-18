<?php

namespace App\Http\Controllers\Api;

use App\Contracts\ActivityRecorder;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(
        protected ActivityRecorder $activity,
    ) {}

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::guard('web')->attempt($credentials, remember: true)) {
            $this->activity->record('auth.failed', null, [
                'tenant_id' => TenantContext::id(),
                'actor_role' => 'anonymous',
                'actor_name' => $credentials['email'],
                'reason' => 'invalid_credentials',
                'email' => $credentials['email'],
            ]);

            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        /** @var User $user */
        $user = Auth::guard('web')->user();
        $tenant = TenantContext::tenant();

        if (! $user->is_active) {
            $this->failLogin($user, 'inactive');
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            throw ValidationException::withMessages([
                'email' => ['This account is inactive. Contact your restaurant administrator.'],
            ]);
        }

        if (! $user->role->canSignIn()) {
            $this->failLogin($user, 'role_cannot_sign_in');
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            throw ValidationException::withMessages([
                'email' => ['This role is roster-only and cannot sign in to Restora.'],
            ]);
        }

        if ($tenant) {
            if ($user->role === UserRole::PlatformSuperAdmin || $user->tenant_id !== $tenant->id) {
                $this->failLogin($user, 'wrong_restaurant');
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                throw ValidationException::withMessages([
                    'email' => ['These credentials do not belong to this restaurant.'],
                ]);
            }

            if (! $tenant->is_active) {
                $this->failLogin($user, 'tenant_inactive');
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                throw ValidationException::withMessages([
                    'email' => ['This restaurant account is inactive.'],
                ]);
            }
        } else {
            if ($user->role !== UserRole::PlatformSuperAdmin) {
                $this->failLogin($user, 'not_platform_admin');
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                throw ValidationException::withMessages([
                    'email' => ['Only platform administrators can sign in here.'],
                ]);
            }
        }

        $request->session()->regenerate();

        $this->activity->record('auth.login', $user, [
            'tenant_id' => $user->tenant_id ?? TenantContext::id(),
        ]);

        $tenantPayload = $tenant ? $tenant->authPayload() : null;

        return response()->json([
            'user' => $this->userPayload($user),
            'tenant' => $tenantPayload,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        if ($user) {
            $this->activity->record('auth.logout', $user, [
                'tenant_id' => $user->tenant_id,
            ]);
        }

        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Logged out.']);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();

        $contextTenant = TenantContext::tenant();

        // Tenant staff must never receive another restaurant's payload via host/header mismatch.
        if ($user && $user->role !== UserRole::PlatformSuperAdmin && $user->tenant_id) {
            if ($contextTenant && $contextTenant->id !== $user->tenant_id) {
                abort(403, 'Tenant mismatch.');
            }

            $user->loadMissing('tenant');

            return response()->json([
                'user' => $this->userPayload($user),
                'tenant' => $user->tenant?->authPayload(),
            ]);
        }

        return response()->json([
            'user' => $user ? $this->userPayload($user) : null,
            'tenant' => $contextTenant ? $contextTenant->authPayload() : null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'tenant_id' => $user->tenant_id,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'full_name' => $user->fullName(),
            'email' => $user->email,
            'mobile_number' => $user->mobile_number,
            'profile_picture' => $user->profile_picture
                ? url('storage/'.$user->profile_picture)
                : null,
            'role' => $user->role->value,
            'floor_id' => $user->floor_id,
            'floor_ids' => $user->floor_ids ?? ($user->floor_id ? [$user->floor_id] : []),
            'is_active' => (bool) $user->is_active,
            'must_change_password' => (bool) $user->must_change_password,
        ];
    }

    protected function failLogin(User $user, string $reason): void
    {
        $this->activity->record('auth.failed', $user, [
            'tenant_id' => $user->tenant_id ?? TenantContext::id(),
            'actor_id' => $user->id,
            'actor_role' => $user->role instanceof UserRole ? $user->role->value : (string) $user->role,
            'actor_name' => $user->fullName(),
            'reason' => $reason,
            'email' => $user->email,
        ]);
    }
}
