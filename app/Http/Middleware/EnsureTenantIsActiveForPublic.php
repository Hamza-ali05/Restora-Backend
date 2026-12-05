<?php

namespace App\Http\Middleware;

use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTenantIsActiveForPublic
{
    public function handle(Request $request, Closure $next): Response
    {
        $tenant = TenantContext::tenant();

        if ($tenant && ! $tenant->is_active) {
            return response()->json([
                'code' => 'tenant_inactive',
                'message' => 'This restaurant is currently unavailable.',
            ], 423);
        }

        return $next($request);
    }
}
