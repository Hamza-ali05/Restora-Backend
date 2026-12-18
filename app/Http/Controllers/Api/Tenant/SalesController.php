<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Contracts\ActivityRecorder;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Http\Resources\OrderPayload;
use App\Models\Order;
use App\Models\TenantPaymentMethod;
use App\Support\TenantContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class SalesController extends Controller
{
    private const EXPORT_MAX_ROWS = 5000;

    public function __invoke(Request $request): JsonResponse
    {
        [$from, $to, $method] = $this->filters($request);
        $methodRows = TenantPaymentMethod::query()->orderBy('sort_order')->orderBy('label')->get()->keyBy('method');

        $summaryQuery = $this->baseQuery($from, $to, $method);
        $ordersCount = (clone $summaryQuery)->count();
        $grossSales = (float) (clone $summaryQuery)->sum('total');
        $subtotal = (float) (clone $summaryQuery)->sum('subtotal');
        $tax = (float) (clone $summaryQuery)->sum('tax');
        $currency = (clone $summaryQuery)->value('currency') ?: 'PKR';

        $perPage = max(1, min(50, (int) $request->integer('per_page', 20)));
        $page = $this->baseQuery($from, $to, $method)
            ->with(['diningTable.floor', 'items', 'payment', 'events', 'tableSession', 'tenant'])
            ->orderByDesc('delivered_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            'date' => $from->toDateString(),
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'payment_method' => $method,
            'payment_methods' => $methodRows->values()->map(fn (TenantPaymentMethod $row) => [
                'method' => $row->method,
                'label' => $row->label,
                'icon' => $row->icon,
                'is_active' => (bool) $row->is_active,
                'tax_rate_percent' => (float) $row->tax_rate_percent,
            ])->all(),
            'summary' => [
                'completed_orders' => $ordersCount,
                'gross_sales' => $subtotal,
                'subtotal' => $subtotal,
                'tax' => $tax,
                'total' => $grossSales,
                'currency' => $currency,
                'average_ticket' => $ordersCount > 0 ? round($grossSales / $ordersCount, 2) : 0.0,
                'by_payment_method' => $this->byMethod($from, $to, $methodRows),
            ],
            'orders' => collect($page->items())
                ->map(fn (Order $order) => $this->orderRow($order, $methodRows))
                ->values()
                ->all(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'from_row' => $page->firstItem(),
            'to_row' => $page->lastItem(),
        ]);
    }

    public function exportPdf(Request $request, ActivityRecorder $activity): Response
    {
        [$from, $to, $method] = $this->filters($request);
        $methodRows = TenantPaymentMethod::query()->get()->keyBy('method');

        $orders = $this->baseQuery($from, $to, $method)
            ->with(['diningTable'])
            ->orderByDesc('delivered_at')
            ->limit(self::EXPORT_MAX_ROWS)
            ->get();

        $methodLabel = $method !== null
            ? TenantPaymentMethod::describe($method, $methodRows->get($method))['label']
            : 'All payment methods';

        $activity->record('sales.exported', null, [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'payment_method' => $method,
            'rows' => $orders->count(),
        ]);

        $tenant = TenantContext::tenant();
        $pdf = Pdf::loadView('sales.export-pdf', [
            'title' => ($tenant?->name ? $tenant->name.' — ' : '').'Sales report',
            'subtitle' => $from->toFormattedDateString().' – '.$to->toFormattedDateString().' · '.$methodLabel,
            'rows' => $orders->map(fn (Order $order) => [
                'order_number' => $order->order_number,
                'table' => $order->diningTable?->label,
                'delivered_at' => $order->delivered_at?->format('M j, Y g:i A'),
                'method' => TenantPaymentMethod::describe((string) $order->payment_method, $methodRows->get((string) $order->payment_method))['label'],
                'gross' => (float) $order->subtotal,
                'tax' => (float) $order->tax,
                'total' => (float) $order->total,
            ])->all(),
            'totals' => [
                'gross' => (float) $orders->sum('subtotal'),
                'tax' => (float) $orders->sum('tax'),
                'total' => (float) $orders->sum('total'),
            ],
            'currency' => $orders->first()?->currency ?? 'PKR',
        ])->setPaper('a4', 'portrait');

        return $pdf->download('sales-'.$from->toDateString().'-to-'.$to->toDateString().'.pdf');
    }

    /**
     * @return array{0: Carbon, 1: Carbon, 2: ?string}
     */
    protected function filters(Request $request): array
    {
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'date' => ['nullable', 'date'],
            'payment_method' => ['nullable', 'string', 'max:32'],
        ]);

        $legacy = $request->query('date');
        $fromInput = $request->query('from') ?: $legacy;
        $toInput = $request->query('to') ?: $legacy;

        $from = is_string($fromInput) && $fromInput !== '' ? Carbon::parse($fromInput)->startOfDay() : Carbon::today();
        $to = is_string($toInput) && $toInput !== '' ? Carbon::parse($toInput)->endOfDay() : $from->copy()->endOfDay();
        $method = $request->query('payment_method');

        return [$from, $to, is_string($method) && $method !== '' && $method !== 'all' ? $method : null];
    }

    protected function baseQuery(Carbon $from, Carbon $to, ?string $method): Builder
    {
        return Order::query()
            ->where('status', OrderStatus::Delivered)
            ->whereBetween('delivered_at', [$from, $to])
            ->when($method !== null, function (Builder $query) use ($method) {
                $methods = $method === PaymentMethod::Cash->value
                    ? [PaymentMethod::Cash->value, PaymentMethod::PayAtTable->value]
                    : [$method];
                $query->whereIn('payment_method', $methods);
            });
    }

    /**
     * One entry per active payment method (zeros included) plus any inactive one that still has sales.
     *
     * @param  Collection<string, TenantPaymentMethod>  $methodRows
     * @return list<array<string, mixed>>
     */
    protected function byMethod(Carbon $from, Carbon $to, Collection $methodRows): array
    {
        $sums = $this->baseQuery($from, $to, null)
            ->select(
                'payment_method',
                DB::raw('COUNT(*) as orders_count'),
                DB::raw('SUM(subtotal) as gross'),
                DB::raw('SUM(tax) as tax'),
                DB::raw('SUM(total) as amount'),
            )
            ->groupBy('payment_method')
            ->get()
            ->groupBy(fn ($row) => $row->payment_method === PaymentMethod::PayAtTable->value
                ? PaymentMethod::Cash->value
                : (string) $row->payment_method);

        $keys = $methodRows->filter(fn (TenantPaymentMethod $row) => $row->is_active)->keys()
            ->merge($sums->keys())
            ->unique()
            ->values();

        return $keys->map(function (string $key) use ($sums, $methodRows) {
            $rows = $sums->get($key, collect());

            return [
                ...TenantPaymentMethod::describe($key, $methodRows->get($key)),
                'orders_count' => (int) $rows->sum('orders_count'),
                'gross' => round((float) $rows->sum('gross'), 2),
                'tax' => round((float) $rows->sum('tax'), 2),
                'amount' => round((float) $rows->sum('amount'), 2),
            ];
        })->all();
    }

    /**
     * @param  Collection<string, TenantPaymentMethod>  $methodRows
     * @return array<string, mixed>
     */
    protected function orderRow(Order $order, Collection $methodRows): array
    {
        $key = (string) $order->payment_method;

        return [
            ...OrderPayload::make($order),
            'payment_method_label' => TenantPaymentMethod::describe($key, $methodRows->get($key))['label'],
        ];
    }
}
