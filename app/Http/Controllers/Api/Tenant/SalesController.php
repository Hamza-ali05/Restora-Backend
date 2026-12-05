<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\OrderPayload;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class SalesController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $dateInput = $request->query('date');
        $day = is_string($dateInput) && $dateInput !== ''
            ? Carbon::parse($dateInput)->startOfDay()
            : Carbon::today();

        $completed = Order::query()
            ->with(['diningTable.floor', 'items', 'payment', 'events', 'tableSession', 'tenant'])
            ->where('status', OrderStatus::Delivered)
            ->whereDate('delivered_at', $day)
            ->orderByDesc('delivered_at')
            ->orderByDesc('id');

        $summaryQuery = Order::query()
            ->where('status', OrderStatus::Delivered)
            ->whereDate('delivered_at', $day);

        $ordersCount = (clone $summaryQuery)->count();
        $grossSales = (float) (clone $summaryQuery)->sum('total');
        $subtotal = (float) (clone $summaryQuery)->sum('subtotal');
        $tax = (float) (clone $summaryQuery)->sum('tax');
        $currency = (clone $summaryQuery)->value('currency') ?: 'PKR';

        $perPage = max(1, min(50, (int) $request->integer('per_page', 20)));
        $page = $completed->paginate($perPage);

        return response()->json([
            'date' => $day->toDateString(),
            'summary' => [
                'completed_orders' => $ordersCount,
                'gross_sales' => $grossSales,
                'subtotal' => $subtotal,
                'tax' => $tax,
                'currency' => $currency,
                'average_ticket' => $ordersCount > 0 ? round($grossSales / $ordersCount, 2) : 0.0,
            ],
            'orders' => collect($page->items())
                ->map(fn (Order $order) => OrderPayload::make($order))
                ->values()
                ->all(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'from' => $page->firstItem(),
            'to' => $page->lastItem(),
        ]);
    }
}
