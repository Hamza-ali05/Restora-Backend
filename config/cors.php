<?php

$frontendUrl = rtrim((string) env('FRONTEND_URL', 'http://localhost:5173'), '/');

// Extra explicit SPA origins (comma-separated), e.g. a Netlify preview URL.
$extraOrigins = array_values(array_filter(array_map(
    static fn (string $origin): string => rtrim(trim($origin), '/'),
    explode(',', (string) env('CORS_ALLOWED_ORIGINS', ''))
)));

$tenantBase = strtolower(trim((string) env('TENANT_BASE_DOMAIN', 'restora.com')));
$tenantBase = ltrim($tenantBase, '.');

// Escape for regex; allow optional subdomain (tenant slug).
$escapedTenantBase = preg_quote($tenantBase, '#');

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie', 'storage/*', 'broadcasting/auth'],

    'allowed_methods' => ['*'],

    // Prefer FRONTEND_URL for the central SPA; add CORS_ALLOWED_ORIGINS for extras.
    'allowed_origins' => array_values(array_unique(array_filter([
        $frontendUrl,
        ...$extraOrigins,
    ]))),

    // {slug}.localhost:5173 (local) and {slug}.{TENANT_BASE_DOMAIN} (production).
    'allowed_origins_patterns' => array_values(array_filter([
        '#^https?://([a-z0-9-]+\.)?localhost(:\d+)?$#',
        '#^https?://([a-z0-9-]+\.)?127\.0\.0\.1(:\d+)?$#',
        '#^https?://([a-z0-9-]+\.)?restora\.com$#',
        $tenantBase !== '' && $tenantBase !== 'restora.com'
            ? '#^https?://([a-z0-9-]+\.)?'.$escapedTenantBase.'$#i'
            : null,
        // Netlify preview / production app hosts (platform SPA).
        '#^https://[a-z0-9-]+--[a-z0-9-]+\.netlify\.app$#i',
        '#^https://[a-z0-9-]+\.netlify\.app$#i',
    ])),

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,

];
