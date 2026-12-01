<?php

namespace App\Http\Resources;

use App\Models\Order;
use App\Support\Mask;

class OrderPayload
{
    /**
     * @return array<string, mixed>
     */
    public static function make(Order $order, bool $public = false): array
    {
        $order->loadMissing(['items', 'payment', 'events', 'diningTable', 'tableSession']);

        $stages = collect($order->events)->map(fn ($event) => [
            'id' => $event->id,
            'from_status' => $event->from_status?->value,
            'to_status' => $event->to_status->value,
            'label' => $event->label,
            'actor_role' => $event->actor_role,
            'happened_at' => $event->happened_at,
            'meta' => $event->meta,
        ])->values()->all();

        $payload = [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'status' => $order->status->value,
            'status_label' => $order->status->label(),
            'payment_method' => $order->payment_method->value,
            'subtotal' => (float) $order->subtotal,
            'tax' => (float) $order->tax,
            'total' => (float) $order->total,
            'currency' => $order->currency,
            'notes' => $order->notes,
            'estimated_minutes' => $order->estimated_minutes,
            'accepted_at' => $order->accepted_at,
            'preparing_at' => $order->preparing_at,
            'ready_at' => $order->ready_at,
            'delivered_at' => $order->delivered_at,
            'cancelled_at' => $order->cancelled_at,
            'created_at' => $order->created_at,
            'dining_table' => $order->diningTable ? [
                'id' => $order->diningTable->id,
                'code' => $order->diningTable->code,
                'label' => $order->diningTable->label,
            ] : null,
            'items' => $order->items->map(fn ($item) => [
                'id' => $item->id,
                'name' => $item->name,
                'quantity' => $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'line_total' => (float) $item->line_total,
                'notes' => $item->notes,
            ])->values()->all(),
            'payment' => $order->payment ? [
                'id' => $order->payment->id,
                'method' => $order->payment->method->value,
                'amount' => (float) $order->payment->amount,
                'status' => $order->payment->status->value,
                'reference' => $order->payment->reference,
                'paid_at' => $order->payment->paid_at,
            ] : null,
            'stages' => $stages,
            'timeline' => self::timeline($order),
        ];

        if (! $public && $order->tableSession) {
            $payload['guest'] = [
                'name' => $order->tableSession->guest_name,
                'phone' => $order->tableSession->guest_phone,
                'name_masked' => Mask::name($order->tableSession->guest_name),
                'phone_masked' => Mask::phone($order->tableSession->guest_phone),
            ];
        }

        return $payload;
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected static function timeline(Order $order): array
    {
        $flow = [
            'pending' => 'Order placed',
            'accepted' => 'Floor manager accepted',
            'preparing' => 'Kitchen preparing',
            'ready' => 'Ready for waiter',
            'delivered' => 'Served at table',
        ];

        $reached = collect($order->events)->pluck('to_status')->map(fn ($s) => $s->value)->all();
        $current = $order->status->value;
        $cancelled = $current === 'cancelled';

        $timeline = [];
        foreach ($flow as $key => $label) {
            $done = in_array($key, $reached, true) || ($current === 'delivered' && array_search($key, array_keys($flow)) <= array_search('delivered', array_keys($flow)));
            $active = ! $cancelled && $current === $key;
            $timeline[] = [
                'key' => $key,
                'label' => $label,
                'done' => $done && ! $active ? true : in_array($key, $reached, true),
                'active' => $active,
            ];
        }

        if ($cancelled) {
            $timeline[] = [
                'key' => 'cancelled',
                'label' => 'Cancelled',
                'done' => true,
                'active' => true,
            ];
        }

        return $timeline;
    }
}
