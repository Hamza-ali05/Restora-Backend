<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\DiningTable;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\User;
use App\Services\TenantUrlBuilder;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

class DashboardController extends Controller
{
    public function __construct(
        protected TenantUrlBuilder $urls,
    ) {}

    public function __invoke(): JsonResponse
    {
        $tenant = TenantContext::tenant();
        abort_unless($tenant, 404);

        $today = Carbon::today();

        $ordersToday = Order::query()->whereDate('created_at', $today)->count();
        $pending = Order::query()->where('status', OrderStatus::Pending)->count();
        $accepted = Order::query()->where('status', OrderStatus::Accepted)->count();
        $preparing = Order::query()->where('status', OrderStatus::Preparing)->count();
        $ready = Order::query()->where('status', OrderStatus::Ready)->count();
        $deliveredToday = Order::query()
            ->where('status', OrderStatus::Delivered)
            ->whereDate('delivered_at', $today)
            ->count();
        $revenueToday = (float) Order::query()
            ->where('status', OrderStatus::Delivered)
            ->whereDate('delivered_at', $today)
            ->sum('total');

        return response()->json([
            'restaurant' => [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'address_line_1' => $tenant->address_line_1,
                'address_line_2' => $tenant->address_line_2,
                'full_address' => $tenant->full_address,
                'location' => $tenant->full_address,
                'logo' => $tenant->logoUrl(),
                'restaurant_qr_token' => $tenant->restaurant_qr_token,
                'restaurant_qr_url' => $tenant->restaurant_qr_token
                    ? $this->urls->restaurantQrUrl($tenant)
                    : null,
            ],
            'stats' => [
                'orders_today' => $ordersToday,
                'pending' => $pending,
                'accepted' => $accepted,
                'preparing' => $preparing,
                'in_kitchen' => $accepted + $preparing,
                'ready' => $ready,
                'delivered_today' => $deliveredToday,
                'revenue_today' => $revenueToday,
                'tables_active' => DiningTable::query()->where('is_active', true)->count(),
                'menu_items' => MenuItem::query()->where('is_available', true)->count(),
                'staff' => User::query()
                    ->whereNotNull('tenant_id')
                    ->where('role', '!=', UserRole::SuperAdmin)
                    ->count(),
            ],
        ]);
    }
}
