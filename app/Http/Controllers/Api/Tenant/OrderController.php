<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Enums\OrderStatus;
use App\Enums\RejectionReasonCode;
use App\Http\Controllers\Controller;
use App\Http\Resources\OrderPayload;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\OrderModificationService;
use App\Services\OrderWorkflow;
use App\Support\ManagerFloorScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $status = $request->string('status')->toString();
        $role = $request->user()?->role?->value;

        $query = Order::query()
            ->with(['items', 'payment', 'events', 'diningTable.floor', 'tableSession'])
            ->orderByDesc('created_at');

        ManagerFloorScope::constrainOrders($query, $request->user());

        if ($status !== '') {
            $query->where('status', $status);
        } elseif (in_array($role, ['manager', 'admin', 'super_admin'], true)) {
            $query->where(function ($q) {
                $q->whereIn('status', [
                    OrderStatus::Pending->value,
                    OrderStatus::Accepted->value,
                    OrderStatus::Preparing->value,
                    OrderStatus::Ready->value,
                    OrderStatus::Delivered->value,
                ])->orWhere(fn ($cancelled) => $cancelled
                    ->where('status', OrderStatus::Cancelled->value)
                    ->where('cancelled_at', '>=', now()->startOfDay()));
            });
        }

        $orders = $query->limit(100)->get()->map(fn (Order $order) => OrderPayload::make($order));

        return response()->json(['orders' => $orders]);
    }

    public function show(Order $order): JsonResponse
    {
        ManagerFloorScope::assertOrderAccessible($order, request()->user());

        return response()->json(['order' => OrderPayload::make($order)]);
    }

    public function transition(Request $request, Order $order, OrderWorkflow $workflow): JsonResponse
    {
        ManagerFloorScope::assertOrderAccessible($order, $request->user());

        $data = $request->validate([
            'status' => ['required', Rule::in(OrderStatus::values())],
            'rejection_reason_code' => [
                'nullable',
                'required_if:status,cancelled',
                Rule::in(RejectionReasonCode::values()),
            ],
            'rejection_note' => ['nullable', 'string', 'max:1000'],
            'password' => ['nullable', 'string', 'required_if:status,cancelled'],
        ]);

        if ($data['status'] === OrderStatus::Cancelled->value
            && ! Hash::check((string) ($data['password'] ?? ''), (string) $request->user()->password)) {
            throw ValidationException::withMessages([
                'password' => ['The password is incorrect.'],
            ]);
        }

        $updated = $workflow->transition(
            $order,
            OrderStatus::from($data['status']),
            $request->user(),
            [
                'rejection_reason_code' => $data['rejection_reason_code'] ?? null,
                'rejection_note' => $data['rejection_note'] ?? null,
            ],
        );

        return response()->json(['order' => OrderPayload::make($updated)]);
    }

    public function removeItem(
        Request $request,
        Order $order,
        OrderItem $item,
        OrderModificationService $modifications,
    ): JsonResponse {
        abort_unless($item->order_id === $order->id, 404);
        ManagerFloorScope::assertOrderAccessible($order, $request->user());

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'quantity' => ['nullable', 'integer', 'min:1'],
            'acknowledge_waste' => ['sometimes', 'boolean'],
        ]);

        $updated = $modifications->removeItem(
            $order,
            $item,
            $request->user(),
            $data['reason'],
            $data['quantity'] ?? null,
            (bool) ($data['acknowledge_waste'] ?? false),
        );

        return response()->json(['order' => OrderPayload::make($updated)]);
    }

    public function addItem(
        Request $request,
        Order $order,
        OrderModificationService $modifications,
    ): JsonResponse {
        ManagerFloorScope::assertOrderAccessible($order, $request->user());

        $data = $request->validate([
            'menu_item_id' => ['required', 'uuid'],
            'quantity' => ['required', 'integer', 'min:1', 'max:99'],
            'notes' => ['nullable', 'string', 'max:500'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $updated = $modifications->addItem(
            $order,
            $request->user(),
            $data['menu_item_id'],
            (int) $data['quantity'],
            $data['notes'] ?? null,
            $data['reason'] ?? null,
        );

        return response()->json(['order' => OrderPayload::make($updated)], 201);
    }
}
