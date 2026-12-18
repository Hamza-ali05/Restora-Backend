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
        $order->loadMissing(['items.addons', 'payment', 'events', 'diningTable.floor', 'tableSession', 'tenant']);

        $stages = collect($order->events)->map(fn ($event) => [
            'id' => $event->id,
            'type' => $event->type ?? 'status_change',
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
            'status_label' => $order->status->label($order),
            'payment_method' => (string) $order->payment_method,
            'tax_rate_percent' => $order->tax_rate_percent !== null ? (float) $order->tax_rate_percent : null,
            'subtotal' => (float) $order->subtotal,
            'tax' => (float) $order->tax,
            'total' => (float) $order->total,
            'currency' => $order->currency,
            'notes' => $order->notes,
            'estimated_minutes' => $order->estimated_minutes,
            'party_size' => $order->tableSession?->party_size,
            'confirmed_at' => $order->confirmed_at,
            'preparing_at' => $order->preparing_at,
            'kitchen_started_at' => $order->kitchen_started_at,
            'ready_at' => $order->ready_at,
            'delivered_at' => $order->delivered_at,
            'cancelled_at' => $order->cancelled_at,
            'sla' => self::sla($order),
            'created_at' => $order->created_at,
            'dining_table' => $order->diningTable ? [
                'id' => $order->diningTable->id,
                'code' => $order->diningTable->code,
                'label' => $order->diningTable->label,
                'floor' => $order->diningTable->floor ? [
                    'id' => $order->diningTable->floor->id,
                    'name' => $order->diningTable->floor->name,
                ] : null,
            ] : null,
            'items' => $order->items->map(fn ($item) => [
                'id' => $item->id,
                'name' => $item->name,
                'quantity' => $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'line_total' => (float) $item->line_total,
                'notes' => $item->notes,
                'addons' => $item->addons->map(fn ($addon) => [
                    'id' => $addon->id,
                    'name' => $addon->name,
                    'quantity' => (int) ($addon->quantity ?? 1),
                    'unit_price' => (float) $addon->unit_price,
                ])->values()->all(),
            ])->values()->all(),
            'payment' => $order->payment ? [
                'id' => $order->payment->id,
                'method' => (string) $order->payment->method,
                'amount' => (float) $order->payment->amount,
                'status' => $order->payment->status->value,
                'reference' => $order->payment->reference,
                'paid_at' => $order->payment->paid_at,
            ] : null,
            'stages' => $stages,
            'timeline' => self::timeline($order),
        ];

        if (! $public) {
            $payload['rejection_reason_code'] = $order->rejection_reason_code?->value;
            $payload['rejection_note'] = $order->rejection_note;
            $payload['confirmed_by'] = $order->confirmed_by;
        }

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
     * @return array{due_at: mixed, seconds_remaining: int|null, state: string, escalation_level: int}|null
     */
    protected static function sla(Order $order): ?array
    {
        if ($order->sla_due_at === null && $order->confirmed_at === null) {
            return null;
        }

        $dueAt = $order->sla_due_at;
        $secondsRemaining = null;
        $state = 'ok';
        $level = (int) ($order->sla_escalation_level ?? 0);

        if ($dueAt !== null) {
            $secondsRemaining = (int) now()->diffInSeconds($dueAt, false);
            if ($order->sla_breached_at !== null || $level >= 1 || $secondsRemaining < 0) {
                $state = 'breached';
            } else {
                $windowSeconds = max(1, (int) ($order->confirmed_at
                    ? $order->confirmed_at->diffInSeconds($dueAt)
                    : 600));
                $elapsedRatio = 1 - ($secondsRemaining / $windowSeconds);
                if ($elapsedRatio >= 0.7) {
                    $state = 'warning';
                }
            }
        } elseif ($order->sla_breached_at !== null || $level >= 1) {
            $state = 'breached';
        }

        return [
            'due_at' => $dueAt,
            'seconds_remaining' => $secondsRemaining,
            'state' => $state,
            'escalation_level' => $level,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected static function timeline(Order $order): array
    {
        $flow = [
            'pending' => 'Order placed',
            'accepted' => 'Order confirmed',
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
                'label' => $order->rejection_reason_code ? 'Unapproved' : 'Cancelled',
                'done' => true,
                'active' => true,
            ];
        }

        return $timeline;
    }
}
