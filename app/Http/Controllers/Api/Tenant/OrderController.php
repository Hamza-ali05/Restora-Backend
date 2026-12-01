<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\OrderPayload;
use App\Models\Order;
use App\Services\OrderWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $status = $request->string('status')->toString();
        $role = $request->user()?->role?->value;

        $query = Order::query()
            ->with(['items', 'payment', 'events', 'diningTable', 'tableSession'])
            ->orderByDesc('created_at');

        if ($status !== '') {
            $query->where('status', $status);
        } elseif ($role === 'manager') {
            $query->whereIn('status', [
                OrderStatus::Pending->value,
                OrderStatus::Accepted->value,
                OrderStatus::Preparing->value,
                OrderStatus::Ready->value,
            ]);
        } elseif ($role === 'kitchen') {
            $query->whereIn('status', [
                OrderStatus::Accepted->value,
                OrderStatus::Preparing->value,
            ]);
        } elseif ($role === 'waiter') {
            $query->where('status', OrderStatus::Ready->value);
        }

        $orders = $query->limit(100)->get()->map(fn (Order $order) => OrderPayload::make($order));

        return response()->json(['orders' => $orders]);
    }

    public function show(Order $order): JsonResponse
    {
        return response()->json(['order' => OrderPayload::make($order)]);
    }

    public function transition(Request $request, Order $order, OrderWorkflow $workflow): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(OrderStatus::values())],
        ]);

        $updated = $workflow->transition(
            $order,
            OrderStatus::from($data['status']),
            $request->user()
        );

        return response()->json(['order' => OrderPayload::make($updated)]);
    }
}
