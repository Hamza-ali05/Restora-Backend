<?php

use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\EnsureTenantFeature;
use App\Http\Middleware\EnsureTenant;
use App\Http\Middleware\EnsureTenantIsActiveForPublic;
use App\Http\Middleware\EnsureUserBelongsToTenant;
use App\Http\Middleware\ResolveTenant;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'role' => EnsureRole::class,
            'tenant' => EnsureTenant::class,
            'tenant.user' => EnsureUserBelongsToTenant::class,
            'tenant.public' => EnsureTenantIsActiveForPublic::class,
            'feature' => EnsureTenantFeature::class,
        ]);

        $middleware->api(prepend: [
            EnsureFrontendRequestsAreStateful::class,
            ResolveTenant::class,
            SecurityHeaders::class,
        ]);

        $middleware->web(prepend: [
            ResolveTenant::class,
            SecurityHeaders::class,
        ]);

        $frontendUrl = rtrim((string) env('FRONTEND_URL', 'http://localhost:5173'), '/');

        $middleware->redirectGuestsTo(function (Request $request) use ($frontendUrl) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return null;
            }

            // Platform console login is intentionally non-advertised
            return $frontendUrl.'/superadmin-login';
        });

        $middleware->validateCsrfTokens(except: [
            // SPA uses cookie + CSRF header; keep defaults
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }

            $frontendUrl = rtrim((string) env('FRONTEND_URL', 'http://localhost:5173'), '/');

            return redirect()->away($frontendUrl.'/superadmin-login');
        });
    })->create();
