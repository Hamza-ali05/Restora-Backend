<?php

namespace App\Services;

use App\Events\Broadcast\ActivityRecorded;
use App\Events\Broadcast\ComplaintCreated;
use App\Events\Broadcast\ComplaintUpdated;
use App\Events\Broadcast\GameStateChanged;
use App\Events\Broadcast\InventoryLowBroadcast;
use App\Events\Broadcast\NotificationCreated;
use App\Events\Broadcast\OrderModified;
use App\Events\Broadcast\OrderPlaced;
use App\Events\Broadcast\OrderStatusChanged;
use App\Events\Broadcast\OrderStatusChangedNow;
use App\Events\Broadcast\QueueAssigned;
use App\Events\Broadcast\QueueUpdated;
use App\Events\Broadcast\SlaBreached;
use App\Events\Broadcast\TableStatusChanged;
use App\Models\AppNotification;
use App\Models\Complaint;
use App\Models\DiningTable;
use App\Models\InventoryItem;
use App\Models\Order;
use App\Models\QueueEntry;
use Illuminate\Support\Facades\DB;

class BroadcastDispatcher
{
    /**
     * @param  array<string, mixed>  $extra
     */
    public function orderPlaced(Order $order, array $extra = []): void
    {
        $this->send(new OrderPlaced([
            'tenant_id' => $order->tenant_id,
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'status' => $order->status->value ?? (string) $order->status,
            'dining_table_id' => $order->dining_table_id,
            'table_session_id' => $order->table_session_id,
            ...$extra,
        ]));
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public function orderStatusChanged(Order $order, string $fromStatus, array $extra = []): void
    {
        $to = $order->status->value ?? (string) $order->status;
        $payload = [
            'tenant_id' => $order->tenant_id,
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'from_status' => $fromStatus,
            'status' => $to,
            'dining_table_id' => $order->dining_table_id,
            'table_session_id' => $order->table_session_id,
            'sla_escalation_level' => $order->sla_escalation_level,
            ...$extra,
        ];

        $event = in_array($to, ['preparing', 'ready'], true)
            ? new OrderStatusChangedNow($payload)
            : new OrderStatusChanged($payload);

        $this->send($event);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public function orderModified(Order $order, string $action, array $extra = []): void
    {
        $this->send(new OrderModified([
            'tenant_id' => $order->tenant_id,
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'status' => $order->status->value ?? (string) $order->status,
            'action' => $action,
            'dining_table_id' => $order->dining_table_id,
            ...$extra,
        ]));
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public function slaBreached(Order $order, int $level, array $extra = []): void
    {
        $this->send(new SlaBreached([
            'tenant_id' => $order->tenant_id,
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'level' => $level,
            'sla_due_at' => $order->sla_due_at?->toIso8601String(),
            'dining_table_id' => $order->dining_table_id,
            ...$extra,
        ]));
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public function complaintCreated(Complaint $complaint, array $extra = []): void
    {
        $this->send(new ComplaintCreated([
            'tenant_id' => $complaint->tenant_id,
            'complaint_id' => $complaint->id,
            'type' => $complaint->type->value ?? (string) $complaint->type,
            'priority' => $complaint->priority->value ?? (string) $complaint->priority,
            'status' => $complaint->status->value ?? (string) $complaint->status,
            'dining_table_id' => $complaint->dining_table_id,
            'order_id' => $complaint->order_id,
            ...$extra,
        ]));
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public function complaintUpdated(Complaint $complaint, array $extra = []): void
    {
        $this->send(new ComplaintUpdated([
            'tenant_id' => $complaint->tenant_id,
            'complaint_id' => $complaint->id,
            'status' => $complaint->status->value ?? (string) $complaint->status,
            'priority' => $complaint->priority->value ?? (string) $complaint->priority,
            'assigned_to' => $complaint->assigned_to,
            ...$extra,
        ]));
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public function tableStatusChanged(DiningTable $table, ?string $from, string $to, array $extra = []): void
    {
        $this->send(new TableStatusChanged([
            'tenant_id' => $table->tenant_id,
            'dining_table_id' => $table->id,
            'code' => $table->code,
            'from' => $from,
            'status' => $to,
            ...$extra,
        ]));
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public function queueUpdated(QueueEntry $entry, array $extra = []): void
    {
        $this->send(new QueueUpdated([
            'tenant_id' => $entry->tenant_id,
            'queue_entry_id' => $entry->id,
            'queue_token' => $entry->queue_token,
            'status' => $entry->status->value ?? (string) $entry->status,
            'party_size' => $entry->party_size,
            'assigned_table_id' => $entry->assigned_table_id,
            ...$extra,
        ]));
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public function queueAssigned(QueueEntry $entry, array $extra = []): void
    {
        $this->send(new QueueAssigned([
            'tenant_id' => $entry->tenant_id,
            'queue_entry_id' => $entry->id,
            'queue_token' => $entry->queue_token,
            'status' => $entry->status->value ?? (string) $entry->status,
            'assigned_table_id' => $entry->assigned_table_id,
            'party_size' => $entry->party_size,
            ...$extra,
        ]));
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public function inventoryLow(InventoryItem $item, float $quantityAfter, float $reorderLevel, array $extra = []): void
    {
        $this->send(new InventoryLowBroadcast([
            'tenant_id' => $item->tenant_id,
            'inventory_item_id' => $item->id,
            'sku' => $item->sku,
            'name' => $item->name,
            'quantity_after' => $quantityAfter,
            'reorder_level' => $reorderLevel,
            ...$extra,
        ]));
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public function notificationCreated(AppNotification $notification, array $extra = []): void
    {
        if (! $notification->user_id) {
            return;
        }

        $this->send(new NotificationCreated([
            'tenant_id' => $notification->tenant_id,
            'user_id' => $notification->user_id,
            'notification_id' => $notification->id,
            'type' => $notification->type->value ?? (string) $notification->type,
            'title' => $notification->title,
            'severity' => $notification->severity->value ?? (string) $notification->severity,
            'order_id' => $notification->order_id,
            'table_id' => $notification->table_id,
            ...$extra,
        ]));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function gameStateChanged(array $payload): void
    {
        $this->send(new GameStateChanged($payload));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function activityRecorded(array $payload): void
    {
        $this->send(new ActivityRecorded($payload));
    }

    protected function send(object $event): void
    {
        // Events also set $afterCommit = true for queued BroadcastEvent jobs.
        // Defer the whole dispatch while a DB transaction is open so
        // ShouldBroadcastNow (dispatchNow) still waits for commit.
        if (DB::transactionLevel() > 0) {
            DB::afterCommit(fn () => $this->broadcastSafely($event));

            return;
        }

        $this->broadcastSafely($event);
    }

    /**
     * Realtime updates are best-effort: an unreachable broadcast server must
     * be logged, never fail the request (login, order, etc.) that raised it.
     */
    protected function broadcastSafely(object $event): void
    {
        try {
            broadcast($event);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
