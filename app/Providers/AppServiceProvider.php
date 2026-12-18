<?php

namespace App\Providers;

use App\Contracts\ActivityRecorder;
use App\Events\InventoryLow;
use App\Events\OrderCancelled;
use App\Events\OrderItemRemoved;
use App\Events\SessionEstimateChanged;
use App\Events\TableOccupancyChanged;
use App\Listeners\LogInventoryLow;
use App\Listeners\ReassignQueueOnSeatingChange;
use App\Listeners\RevertInventoryOnOrderCancelled;
use App\Listeners\RevertInventoryOnOrderItemRemoved;
use App\Models\ActivityLog;
use App\Models\MenuAddon;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use App\Models\MenuItemIngredient;
use App\Models\User;
use App\Observers\PublicMenuCacheObserver;
use App\Policies\StaffPolicy;
use App\Services\Activity\DatabaseActivityRecorder;
use App\Support\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ActivityRecorder::class, DatabaseActivityRecorder::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::preventLazyLoading(! $this->app->isProduction());

        Gate::policy(User::class, StaffPolicy::class);

        // System-wide password policy: 8–12 chars mixing letters, numbers and symbols.
        Password::defaults(fn () => Password::min(8)->max(12)->letters()->numbers()->symbols());

        // ActivityLog is intentionally unscoped globally (platform SA needs all tenants).
        // On tenant routes, bind only logs that belong to the current restaurant.
        Route::bind('activityLog', function (string $value) {
            $query = ActivityLog::query()->whereKey($value);

            if (TenantContext::check()) {
                $query->where('tenant_id', TenantContext::id());
            }

            return $query->firstOrFail();
        });

        MenuCategory::observe(PublicMenuCacheObserver::class);
        MenuItem::observe(PublicMenuCacheObserver::class);
        MenuItemIngredient::observe(PublicMenuCacheObserver::class);
        MenuAddon::observe(PublicMenuCacheObserver::class);
        MenuDeal::observe(PublicMenuCacheObserver::class);

        Event::listen(TableOccupancyChanged::class, ReassignQueueOnSeatingChange::class);
        Event::listen(SessionEstimateChanged::class, ReassignQueueOnSeatingChange::class);
        Event::listen(OrderItemRemoved::class, RevertInventoryOnOrderItemRemoved::class);
        Event::listen(OrderCancelled::class, RevertInventoryOnOrderCancelled::class);
        Event::listen(InventoryLow::class, LogInventoryLow::class);

        RateLimiter::for('queue-join', function (Request $request) {
            $perMinute = (int) config('restora.queue.join_per_minute', 10);

            return Limit::perMinute($perMinute)->by($request->ip() ?: 'queue-join');
        });

        RateLimiter::for('complaint-create', function (Request $request) {
            $perMinute = (int) config('restora.orders.complaint_per_minute', 5);
            $guest = (string) ($request->input('guest_token')
                ?? $request->query('guest_token')
                ?? $request->header('X-Guest-Token')
                ?? '');

            return Limit::perMinute($perMinute)->by(($request->ip() ?: 'complaint').'|'.$guest);
        });

        $tenantKey = function (Request $request): string {
            $slug = TenantContext::tenant()?->slug
                ?? $request->header('X-Tenant-Slug')
                ?? 'central';

            return strtolower((string) $slug);
        };

        RateLimiter::for('login', function (Request $request) use ($tenantKey) {
            $email = strtolower((string) $request->input('email', ''));

            return Limit::perMinute(5)->by($email.'|'.($request->ip() ?: 'ip').'|'.$tenantKey($request));
        });

        RateLimiter::for('forgot-password', function (Request $request) use ($tenantKey) {
            $email = strtolower((string) $request->input('email', ''));

            return Limit::perMinute(5)->by($email.'|'.($request->ip() ?: 'ip').'|'.$tenantKey($request));
        });

        RateLimiter::for('reset-password', function (Request $request) use ($tenantKey) {
            $email = strtolower((string) $request->input('email', ''));

            return Limit::perMinute(5)->by($email.'|'.($request->ip() ?: 'ip').'|'.$tenantKey($request));
        });

        RateLimiter::for('accept-invite', function (Request $request) {
            return Limit::perMinute(10)->by(($request->ip() ?: 'ip').'|'.substr((string) $request->input('token', ''), 0, 16));
        });

        RateLimiter::for('game-lobby', function (Request $request) {
            $guest = (string) ($request->input('guest_token')
                ?? $request->query('guest_token')
                ?? $request->header('X-Guest-Token')
                ?? '');

            return Limit::perMinute(60)->by(($request->ip() ?: 'ip').'|'.$guest);
        });

        RateLimiter::for('game-move', function (Request $request) {
            $guest = (string) ($request->input('guest_token')
                ?? $request->query('guest_token')
                ?? $request->header('X-Guest-Token')
                ?? '');

            return Limit::perMinute(30)->by(($request->ip() ?: 'ip').'|'.$guest);
        });

        RateLimiter::for('activity-export', function (Request $request) {
            $userId = (string) ($request->user()?->id ?? 'guest');

            return Limit::perMinute(6)->by($userId.'|'.($request->ip() ?: 'ip'));
        });

        RateLimiter::for('public-api', function (Request $request) use ($tenantKey) {
            return Limit::perMinute(60)->by(($request->ip() ?: 'ip').'|'.$tenantKey($request));
        });
    }
}
