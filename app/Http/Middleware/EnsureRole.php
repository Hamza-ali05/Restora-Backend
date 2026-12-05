<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class EnsureRole
{
    /**
     * @param  string  ...$roles  Role values (e.g. platform_super_admin)
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (! $user) {
            abort(401, 'Unauthenticated.');
        }

        $allowed = array_map(
            fn (string $role) => UserRole::from($role),
            $roles
        );

        if (! in_array($user->role, $allowed, true)) {
            Log::warning('Authorization failed: role mismatch', [
                'user_id' => $user->id,
                'user_role' => $user->role?->value,
                'required_roles' => $roles,
                'path' => $request->path(),
                'method' => $request->method(),
            ]);
            abort(403, 'Forbidden.');
        }

        return $next($request);
    }
}
