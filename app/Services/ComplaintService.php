<?php

namespace App\Services;

use App\Contracts\ActivityRecorder;
use App\Enums\ComplaintPriority;
use App\Enums\ComplaintStatus;
use App\Enums\ComplaintType;
use App\Enums\NotificationSeverity;
use App\Enums\NotificationType;
use App\Enums\UserRole;
use App\Models\Complaint;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\TableSession;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ComplaintService
{
    public function __construct(
        protected OrderModificationService $modifications,
        protected ActivityRecorder $activity,
        protected NotificationService $notifications,
        protected BroadcastDispatcher $broadcasts,
    ) {}

    public function createFromGuest(
        TableSession $session,
        ComplaintType $type,
        string $message,
        ?string $orderId = null,
    ): Complaint {
        return DB::transaction(function () use ($session, $type, $message, $orderId) {
            $order = null;
            if ($orderId) {
                $order = Order::query()
                    ->whereKey($orderId)
                    ->where('table_session_id', $session->id)
                    ->first();
                if (! $order) {
                    throw ValidationException::withMessages([
                        'order_id' => ['Order not found for this table session.'],
                    ]);
                }
            }

            $priority = $this->priorityForNewComplaint($session->dining_table_id);

            $complaint = Complaint::query()->create([
                'tenant_id' => $session->tenant_id,
                'table_session_id' => $session->id,
                'order_id' => $order?->id,
                'dining_table_id' => $session->dining_table_id,
                'type' => $type,
                'message' => $message,
                'status' => ComplaintStatus::Open,
                'priority' => $priority,
            ]);

            $this->bumpOpenComplaintsForTable($session->dining_table_id);
            $this->bumpIfOrderLate($complaint, $order);

            $this->activity->record('complaint.created', $complaint, [
                'type' => $type->value,
                'priority' => $priority->value,
            ]);

            $this->notifications->notifyRole(
                $session->tenant_id,
                [UserRole::Manager, UserRole::Admin, UserRole::SuperAdmin],
                NotificationType::ComplaintCreated,
                'New complaint',
                $message,
                $priority === ComplaintPriority::High
                    ? NotificationSeverity::Warning
                    : NotificationSeverity::Info,
                [
                    'complaint_id' => $complaint->id,
                    'type' => $type->value,
                    'priority' => $priority->value,
                ],
                'complaint_created:'.$complaint->id,
                $order?->id,
                $session->dining_table_id,
            );

            $this->broadcasts->complaintCreated($complaint);

            return $complaint->fresh(['diningTable', 'order', 'tableSession']);
        });
    }

    /**
     * @param  array{status?: string, type?: string, floor_id?: string|list<string>}  $filters
     * @return LengthAwarePaginator<int, Complaint>
     */
    public function list(array $filters = [], int $perPage = 50): LengthAwarePaginator
    {
        $query = Complaint::query()
            ->with(['diningTable.floor', 'order', 'assignedToUser', 'resolvedByUser'])
            ->orderByDesc('created_at');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['type'])) {
            $query->where('type', $filters['type']);
        }
        if (! empty($filters['floor_id'])) {
            $floorIds = (array) $filters['floor_id'];
            $query->whereHas('diningTable', fn (Builder $q) => $q->whereIn('floor_id', $floorIds));
        }

        return $query->paginate($perPage);
    }

    /**
     * @param  array{status?: string, priority?: string, assigned_to?: string|null}  $data
     */
    public function assignOrUpdate(Complaint $complaint, User $actor, array $data): Complaint
    {
        return DB::transaction(function () use ($complaint, $actor, $data) {
            if (isset($data['status'])) {
                $complaint->status = ComplaintStatus::from($data['status']);
            }
            if (isset($data['priority'])) {
                $complaint->priority = ComplaintPriority::from($data['priority']);
            }
            if (array_key_exists('assigned_to', $data)) {
                $complaint->assigned_to = $data['assigned_to'];
            }
            $complaint->save();

            $this->activity->record('complaint.updated', $complaint, [
                'actor_id' => $actor->id,
                'fields' => array_keys($data),
            ]);

            $this->broadcasts->complaintUpdated($complaint, ['fields' => array_keys($data)]);

            return $complaint->fresh(['diningTable.floor', 'order', 'assignedToUser', 'resolvedByUser']);
        });
    }

    /**
     * @param  array{
     *   resolution_note: string,
     *   action?: string,
     *   order_item_id?: string|null,
     *   acknowledge_waste?: bool
     * }  $data
     */
    public function resolve(Complaint $complaint, User $actor, array $data): Complaint
    {
        return DB::transaction(function () use ($complaint, $actor, $data) {
            $action = $data['action'] ?? 'none';

            if ($action === 'remove_item') {
                $itemId = $data['order_item_id'] ?? null;
                if (! $itemId || ! $complaint->order_id) {
                    throw ValidationException::withMessages([
                        'order_item_id' => ['An order item is required to remove an item while resolving.'],
                    ]);
                }

                $order = Order::query()->whereKey($complaint->order_id)->firstOrFail();
                $item = OrderItem::query()
                    ->whereKey($itemId)
                    ->where('order_id', $order->id)
                    ->firstOrFail();

                $this->modifications->removeItem(
                    $order,
                    $item,
                    $actor,
                    $data['resolution_note'],
                    null,
                    (bool) ($data['acknowledge_waste'] ?? false),
                );
            }

            $complaint->fill([
                'status' => ComplaintStatus::Resolved,
                'resolution_note' => $data['resolution_note'],
                'resolved_by' => $actor->id,
                'resolved_at' => now(),
            ])->save();

            $this->activity->record('complaint.resolved', $complaint, [
                'action' => $action,
                'actor_id' => $actor->id,
            ]);

            $this->broadcasts->complaintUpdated($complaint, ['action' => $action, 'resolved' => true]);

            return $complaint->fresh(['diningTable.floor', 'order', 'assignedToUser', 'resolvedByUser']);
        });
    }

    protected function priorityForNewComplaint(string $diningTableId): ComplaintPriority
    {
        $openCount = Complaint::query()
            ->where('dining_table_id', $diningTableId)
            ->whereIn('status', [ComplaintStatus::Open->value, ComplaintStatus::InProgress->value])
            ->count();

        return $openCount >= 1 ? ComplaintPriority::High : ComplaintPriority::Normal;
    }

    protected function bumpOpenComplaintsForTable(string $diningTableId): void
    {
        $openCount = Complaint::query()
            ->where('dining_table_id', $diningTableId)
            ->whereIn('status', [ComplaintStatus::Open->value, ComplaintStatus::InProgress->value])
            ->count();

        if ($openCount < 2) {
            return;
        }

        Complaint::query()
            ->where('dining_table_id', $diningTableId)
            ->whereIn('status', [ComplaintStatus::Open->value, ComplaintStatus::InProgress->value])
            ->where('priority', '!=', ComplaintPriority::High->value)
            ->update(['priority' => ComplaintPriority::High->value]);
    }

    /**
     * Raise priority when the linked order has breached kitchen SLA.
     */
    public function bumpIfOrderLate(Complaint $complaint, ?Order $order = null): void
    {
        if (! $order) {
            return;
        }

        $late = $order->sla_breached_at !== null
            || ((int) $order->sla_escalation_level) >= 1
            || ($order->sla_due_at !== null
                && $order->kitchen_started_at === null
                && $order->sla_due_at->isPast());

        if (! $late || $complaint->priority === ComplaintPriority::High) {
            return;
        }

        $complaint->forceFill(['priority' => ComplaintPriority::High])->save();
    }
}
