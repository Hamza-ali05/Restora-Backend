<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserBelongsToTenant
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            abort(401, 'Unauthenticated.');
        }

        $tenant = TenantContext::tenant();

        if (! $tenant) {
            $this->reject($request);

            abort(403, 'Tenant context required.');
        }

        if (! $tenant->is_active) {
            abort(404, 'Tenant not found.');
        }

        if ($user->role === UserRole::PlatformSuperAdmin || $user->tenant_id === null) {
            $this->reject($request);

            abort(403, 'Platform administrators cannot access tenant routes.');
        }

        if ($user->role instanceof UserRole && ! $user->role->canSignIn()) {
            $this->reject($request);

            abort(403, 'This role is roster-only and cannot use the system.');
        }

        if ($user->tenant_id !== $tenant->id) {
            $this->reject($request);

            abort(403, 'You do not belong to this restaurant.');
        }

        return $next($request);
    }

    protected function reject(Request $request): void
    {
        Log::warning('Authorization failed: tenant membership', [
            'user_id' => $request->user()?->id,
            'user_tenant_id' => $request->user()?->tenant_id,
            'context_tenant_id' => TenantContext::id(),
            'path' => $request->path(),
            'method' => $request->method(),
        ]);

        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }
}
