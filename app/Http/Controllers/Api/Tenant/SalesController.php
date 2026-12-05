<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Http\Resources\OrderPayload;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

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

        $byMethod = (clone $summaryQuery)
            ->select('payment_method', DB::raw('COUNT(*) as orders_count'), DB::raw('SUM(total) as amount'))
            ->groupBy('payment_method')
            ->get()
            ->map(function ($row) {
                $raw = $row->payment_method;
                $value = $raw instanceof PaymentMethod ? $raw->value : (string) $raw;
                $method = PaymentMethod::tryFrom($value) ?? PaymentMethod::Cash;

                return [
                    'method' => $method->value,
                    'label' => $method->label(),
                    'icon' => $method->iconKey(),
                    'orders_count' => (int) $row->orders_count,
                    'amount' => (float) $row->amount,
                ];
            })
            ->sortBy(fn (array $row) => match ($row['method']) {
                'cash', 'pay_at_table' => 0,
                'card' => 1,
                'easypaisa' => 2,
                'jazzcash' => 3,
                default => 9,
            })
            ->values()
            ->all();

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
                'by_payment_method' => $byMethod,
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
