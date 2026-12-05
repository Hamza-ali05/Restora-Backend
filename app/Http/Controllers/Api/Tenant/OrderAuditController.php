<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Complaint;
use App\Models\Order;
use App\Models\OrderStatusEvent;
use App\Models\StockMovement;
use App\Support\ManagerFloorScope;
use Illuminate\Http\JsonResponse;

class OrderAuditController extends Controller
{
    public function __invoke(Order $order): JsonResponse
    {
        ManagerFloorScope::assertOrderAccessible($order, request()->user());

        $entries = [];

        ActivityLog::query()
            ->where('tenant_id', $order->tenant_id)
            ->where(function ($q) use ($order) {
                $q->where(function ($q2) use ($order) {
                    $q2->where('subject_type', Order::class)
                        ->where('subject_id', $order->id);
                })->orWhere('properties->order_id', $order->id);
            })
            ->orderBy('created_at')
            ->get()
            ->each(function (ActivityLog $log) use (&$entries) {
                $entries[] = [
                    'at' => $log->created_at,
                    'source' => 'activity',
                    'action' => $log->action,
                    'actor' => $log->actor_name,
                    'detail' => $log->properties,
                ];
            });

        OrderStatusEvent::query()
            ->where('order_id', $order->id)
            ->orderBy('happened_at')
            ->get()
            ->each(function (OrderStatusEvent $event) use (&$entries) {
                $entries[] = [
                    'at' => $event->happened_at ?? $event->created_at,
                    'source' => 'order_status_event',
                    'action' => $event->type ?: ('status.'.($event->to_status?->value ?? 'unknown')),
                    'actor' => null,
                    'detail' => [
                        'from' => $event->from_status?->value,
                        'to' => $event->to_status?->value,
                        'type' => $event->type,
                        'meta' => $event->meta,
                        'label' => $event->label,
                    ],
                ];
            });

        StockMovement::query()
            ->where('order_id', $order->id)
            ->orderBy('created_at')
            ->get()
            ->each(function (StockMovement $m) use (&$entries) {
                $entries[] = [
                    'at' => $m->created_at,
                    'source' => 'inventory',
                    'action' => 'inventory.'.($m->type instanceof \BackedEnum ? $m->type->value : (string) ($m->type ?? 'movement')),
                    'actor' => null,
                    'detail' => [
                        'quantity_delta' => $m->quantity_delta ?? null,
                        'inventory_item_id' => $m->inventory_item_id ?? null,
                    ],
                ];
            });

        Complaint::query()
            ->where('order_id', $order->id)
            ->orderBy('created_at')
            ->get()
            ->each(function (Complaint $c) use (&$entries) {
                $status = $c->status instanceof \BackedEnum ? $c->status->value : (string) $c->status;
                $entries[] = [
                    'at' => $c->created_at,
                    'source' => 'complaint',
                    'action' => 'complaint.'.$status,
                    'actor' => null,
                    'detail' => [
                        'id' => $c->id,
                        'message' => $c->message,
                    ],
                ];
            });

        usort($entries, function ($a, $b) {
            $ta = optional($a['at'])->timestamp ?? 0;
            $tb = optional($b['at'])->timestamp ?? 0;
            if ($ta === $tb) {
                return strcmp((string) $a['action'], (string) $b['action']);
            }

            return $ta <=> $tb;
        });

        return response()->json([
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'entries' => $entries,
        ]);
    }
}
