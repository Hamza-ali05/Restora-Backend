<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Models\DiningTable;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

class DashboardController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $tenant = TenantContext::tenant();
        abort_unless($tenant, 404);

        $today = Carbon::today();

        $ordersToday = Order::query()->whereDate('created_at', $today)->count();
        $pending = Order::query()->where('status', OrderStatus::Pending)->count();
        $preparing = Order::query()->whereIn('status', [OrderStatus::Accepted, OrderStatus::Preparing])->count();
        $ready = Order::query()->where('status', OrderStatus::Ready)->count();
        $deliveredToday = Order::query()
            ->where('status', OrderStatus::Delivered)
            ->whereDate('delivered_at', $today)
            ->count();
        $revenueToday = (float) Order::query()
            ->whereDate('created_at', $today)
            ->where('status', '!=', OrderStatus::Cancelled)
            ->sum('total');

        return response()->json([
            'restaurant' => [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'location' => $tenant->location,
                'logo' => $tenant->logoUrl(),
            ],
            'stats' => [
                'orders_today' => $ordersToday,
                'pending' => $pending,
                'in_kitchen' => $preparing,
                'ready' => $ready,
                'delivered_today' => $deliveredToday,
                'revenue_today' => $revenueToday,
                'tables_active' => DiningTable::query()->where('is_active', true)->count(),
                'menu_items' => MenuItem::query()->where('is_available', true)->count(),
                'staff' => User::query()->whereNotNull('tenant_id')->count(),
            ],
        ]);
    }
}
