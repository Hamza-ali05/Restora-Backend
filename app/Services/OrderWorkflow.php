<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\OrderStatusEvent;
use App\Models\TableSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderWorkflow
{
    /**
     * @param  list<array{menu_item_id: string, quantity: int, notes?: string|null}>  $lines
     */
    public function place(
        TableSession $session,
        array $lines,
        PaymentMethod $paymentMethod,
        ?string $notes = null,
        ?string $guestName = null,
        ?string $guestPhone = null,
    ): Order {
        if ($session->status !== 'open') {
            throw ValidationException::withMessages([
                'guest_token' => ['This table session is closed.'],
            ]);
        }

        if ($lines === []) {
            throw ValidationException::withMessages([
                'items' => ['Add at least one menu item.'],
            ]);
        }

        return DB::transaction(function () use ($session, $lines, $paymentMethod, $notes, $guestName, $guestPhone) {
            if ($guestName || $guestPhone) {
                $session->fill([
                    'guest_name' => $guestName ?: $session->guest_name,
                    'guest_phone' => $guestPhone ?: $session->guest_phone,
                ])->save();
            }

            $menuIds = array_column($lines, 'menu_item_id');
            $menuItems = MenuItem::query()
                ->whereIn('id', $menuIds)
                ->where('is_available', true)
                ->get()
                ->keyBy('id');

            $subtotal = 0.0;
            $maxPrep = 12;
            $normalized = [];

            foreach ($lines as $line) {
                $item = $menuItems->get($line['menu_item_id']);
                if (! $item) {
                    throw ValidationException::withMessages([
                        'items' => ['One or more menu items are unavailable.'],
                    ]);
                }

                $qty = max(1, (int) $line['quantity']);
                $lineTotal = round((float) $item->price * $qty, 2);
                $subtotal += $lineTotal;
                $maxPrep = max($maxPrep, (int) $item->prep_minutes);

                $normalized[] = [
                    'menu_item_id' => $item->id,
                    'name' => $item->name,
                    'quantity' => $qty,
                    'unit_price' => $item->price,
                    'line_total' => $lineTotal,
                    'notes' => $line['notes'] ?? null,
                ];
            }

            $tax = round($subtotal * 0.05, 2);
            $total = round($subtotal + $tax, 2);
            $orderNumber = $this->nextOrderNumber($session->tenant_id);

            $order = Order::query()->create([
                'tenant_id' => $session->tenant_id,
                'table_session_id' => $session->id,
                'dining_table_id' => $session->dining_table_id,
                'order_number' => $orderNumber,
                'status' => OrderStatus::Pending,
                'payment_method' => $paymentMethod,
                'subtotal' => $subtotal,
                'tax' => $tax,
                'total' => $total,
                'currency' => 'PKR',
                'notes' => $notes,
                'estimated_minutes' => $maxPrep + 8,
            ]);

            foreach ($normalized as $row) {
                OrderItem::query()->create([
                    'tenant_id' => $session->tenant_id,
                    'order_id' => $order->id,
                    ...$row,
                ]);
            }

            OrderPayment::query()->create([
                'tenant_id' => $session->tenant_id,
                'order_id' => $order->id,
                'method' => $paymentMethod,
                'amount' => $total,
                'currency' => 'PKR',
                'status' => $paymentMethod === PaymentMethod::PayAtTable
                    ? PaymentStatus::Pending
                    : PaymentStatus::Paid,
                'reference' => strtoupper(substr($paymentMethod->value, 0, 3)).'-'.substr($order->id, 0, 8),
                'paid_at' => $paymentMethod === PaymentMethod::PayAtTable ? null : now(),
            ]);

            $this->recordEvent($order, null, OrderStatus::Pending, null, [
                'estimated_minutes' => $order->estimated_minutes,
            ]);

            return $order->load(['items', 'payment', 'events', 'diningTable']);
        });
    }

    public function transition(Order $order, OrderStatus $to, User $actor): Order
    {
        return DB::transaction(function () use ($order, $to, $actor) {
            $from = $order->status;
            $this->assertTransition($from, $to, $actor->role);

            $order->status = $to;

            match ($to) {
                OrderStatus::Accepted => $order->fill([
                    'accepted_at' => now(),
                    'accepted_by' => $actor->id,
                    'estimated_minutes' => max(10, (int) $order->estimated_minutes - 2),
                ]),
                OrderStatus::Preparing => $order->fill([
                    'preparing_at' => now(),
                    'prepared_by' => $actor->id,
                ]),
                OrderStatus::Ready => $order->fill([
                    'ready_at' => now(),
                    'prepared_by' => $actor->id,
                    'estimated_minutes' => 5,
                ]),
                OrderStatus::Delivered => $order->fill([
                    'delivered_at' => now(),
                    'delivered_by' => $actor->id,
                    'estimated_minutes' => 0,
                ]),
                OrderStatus::Cancelled => $order->fill([
                    'cancelled_at' => now(),
                    'estimated_minutes' => 0,
                ]),
                default => null,
            };

            $order->save();

            $this->recordEvent($order, $from, $to, $actor);

            return $order->fresh(['items', 'payment', 'events', 'diningTable', 'tableSession']);
        });
    }

    public function markPaymentPaid(Order $order): OrderPayment
    {
        return DB::transaction(function () use ($order) {
            $payment = $order->payment()->firstOrFail();
            $payment->status = PaymentStatus::Paid;
            $payment->paid_at = now();
            $payment->save();

            return $payment;
        });
    }

    protected function assertTransition(OrderStatus $from, OrderStatus $to, UserRole $role): void
    {
        $allowed = match ($role) {
            UserRole::Manager, UserRole::TenantOwner, UserRole::Admin => [
                OrderStatus::Pending->value => [OrderStatus::Accepted, OrderStatus::Cancelled],
            ],
            UserRole::Kitchen => [
                OrderStatus::Accepted->value => [OrderStatus::Preparing],
                OrderStatus::Preparing->value => [OrderStatus::Ready],
            ],
            UserRole::Waiter => [
                OrderStatus::Ready->value => [OrderStatus::Delivered],
            ],
            default => [],
        };

        $next = $allowed[$from->value] ?? [];

        if (! in_array($to, $next, true)) {
            throw ValidationException::withMessages([
                'status' => ["Cannot move order from {$from->value} to {$to->value} as {$role->value}."],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    protected function recordEvent(
        Order $order,
        ?OrderStatus $from,
        OrderStatus $to,
        ?User $actor,
        array $meta = [],
    ): void {
        OrderStatusEvent::query()->create([
            'tenant_id' => $order->tenant_id,
            'order_id' => $order->id,
            'from_status' => $from?->value,
            'to_status' => $to->value,
            'label' => $to->label(),
            'actor_id' => $actor?->id,
            'actor_role' => $actor?->role->value,
            'meta' => $meta ?: null,
            'happened_at' => now(),
        ]);
    }

    protected function nextOrderNumber(string $tenantId): string
    {
        $count = Order::query()->where('tenant_id', $tenantId)->lockForUpdate()->count();

        return 'ORD-'.str_pad((string) ($count + 1), 4, '0', STR_PAD_LEFT);
    }
}
