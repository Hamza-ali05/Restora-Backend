<?php

namespace App\Http\Middleware;

use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTenantFeature
{
    /**
     * @param  string  $featureSlug  Feature slug required for this route group (e.g. mvp).
     */
    public function handle(Request $request, Closure $next, string $featureSlug): Response
    {
        $tenant = TenantContext::tenant();

        if (! $tenant) {
            abort(403, 'Tenant context required.');
        }

        if (! $tenant->hasFeature($featureSlug)) {
            abort(403, 'This restaurant does not have access to the required product feature.');
        }

        return $next($request);
    }
}