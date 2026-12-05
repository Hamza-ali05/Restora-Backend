<?php

namespace App\Services;

use App\Models\DiningTable;
use App\Models\Tenant;

class TenantUrlBuilder
{
    public function usesLocalTenantHosts(): bool
    {
        return app()->environment(['local', 'testing']);
    }

    public function baseUrl(Tenant $tenant, ?string $scheme = null): string
    {
        $local = $this->usesLocalTenantHosts();
        $scheme ??= $local ? 'http' : 'https';
        $base = $local
            ? config('tenancy.local_tenant_base_domain')
            : config('tenancy.tenant_base_domain');

        $port = '';
        if ($local) {
            $frontendPort = env('FRONTEND_PORT', '5173');
            $port = ':'.$frontendPort;
        }

        return "{$scheme}://{$tenant->slug}.{$base}{$port}";
    }

    public function tableScanUrl(DiningTable $table, ?string $scheme = null): string
    {
        $table->loadMissing('tenant');
        abort_unless($table->tenant, 404);

        return $this->baseUrl($table->tenant, $scheme).'/t/'.$table->qr_token;
    }

    public function restaurantQrUrl(Tenant $tenant, ?string $scheme = null): string
    {
        abort_unless($tenant->restaurant_qr_token, 422, 'Restaurant QR token is missing.');

        return $this->baseUrl($tenant, $scheme).'/r/'.$tenant->restaurant_qr_token;
    }

    public function acceptInviteUrl(Tenant $tenant, string $token, ?string $scheme = null): string
    {
        return $this->baseUrl($tenant, $scheme).'/accept-invite?token='.urlencode($token);
    }

    public function resetPasswordUrl(Tenant $tenant, string $token, string $email, ?string $scheme = null): string
    {
        $query = http_build_query([
            'token' => $token,
            'email' => $email,
        ]);

        return $this->baseUrl($tenant, $scheme).'/reset-password?'.$query;
    }

    public function platformResetPasswordUrl(string $token, string $email): string
    {
        $base = rtrim((string) config('app.frontend_url', env('FRONTEND_URL', 'http://localhost:5173')), '/');
        $query = http_build_query([
            'token' => $token,
            'email' => $email,
        ]);

        return $base.'/reset-password?'.$query;
    }
}
