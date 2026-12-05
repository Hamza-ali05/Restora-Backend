<?php

namespace App\Services;

use App\Contracts\ActivityRecorder;
use App\Enums\NotificationSeverity;
use App\Enums\NotificationType;
use App\Enums\OrderItemAdjustmentType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Events\OrderItemRemoved;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemAdjustment;
use App\Models\User;
use App\Services\Inventory\OrderInventoryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderModificationService
{
    public function __construct(
        protected OrderWorkflow $workflow,
        protected ActivityRecorder $activity,
        protected OrderInventoryService $orderInventory,
        protected NotificationService $notifications,
        protected BroadcastDispatcher $broadcasts,
    ) {}

    public function removeItem(
        Order $order,
        OrderItem $item,
        User $actor,
        string $reason,
        ?int $quantity = null,
        bool $acknowledgeWaste = false,
    ): Order {
        return DB::transaction(function () use ($order, $item, $actor, $reason, $quantity, $acknowledgeWaste) {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $item = OrderItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();

            $this->assertModifiable($order);
            abort_unless($item->order_id === $order->id, 404);

            $removeQty = $quantity ?? (int) $item->quantity;
            if ($removeQty < 1 || $removeQty > (int) $item->quantity) {
                throw ValidationException::withMessages([
                    'quantity' => ['Quantity must be between 1 and the current line quantity.'],
                ]);
            }

            $wasPreparing = in_array($order->status, [OrderStatus::Preparing, OrderStatus::Ready], true);
            if ($wasPreparing && ! $acknowledgeWaste) {
                throw ValidationException::withMessages([
                    'acknowledge_waste' => ['Acknowledge waste to remove an item that is already preparing.'],
                ]);
            }

            $before = [
                'subtotal' => (float) $order->subtotal,
                'tax' => (float) $order->tax,
                'total' => (float) $order->total,
            ];

            $unit = (float) $item->unit_price;
            $amountDelta = round(-1 * $unit * $removeQty, 2);
            $fullRemove = $removeQty >= (int) $item->quantity;
            $adjustmentType = $fullRemove
                ? OrderItemAdjustmentType::Remove
                : OrderItemAdjustmentType::Reduce;

            $snapshot = $item->replicate();
            $snapshot->id = $item->id;

            // Dispatch before delete so listeners can still FK order_item_id on stock movements.
            OrderItemRemoved::dispatch($order, $snapshot, $removeQty, $wasPreparing);

            if ($fullRemove) {
                $item->delete();
            } else {
                $newQty = (int) $item->quantity - $removeQty;
                $item->fill([
                    'quantity' => $newQty,
                    'line_total' => round($unit * $newQty, 2),
                ])->save();
            }

            OrderItemAdjustment::query()->create([
                'tenant_id' => $order->tenant_id,
                'order_id' => $order->id,
                'order_item_id' => $fullRemove ? null : $item->id,
                'user_id' => $actor->id,
                'type' => $adjustmentType,
                'quantity_delta' => -$removeQty,
                'amount_delta' => $amountDelta,
                'reason' => $reason,
                'created_at' => now(),
            ]);

            $order->load('items');
            $after = $this->workflow->recalculateTotals($order);
            $this->syncPaymentAfterChange($order, $before['total'], $after['total']);

            $this->workflow->recordEvent(
                $order,
                $order->status,
                $order->status,
                $actor,
                [
                    'before' => $before,
                    'after' => $after,
                    'order_item_id' => $snapshot->id,
                    'quantity_removed' => $removeQty,
                    'was_preparing' => $wasPreparing,
                    'reason' => $reason,
                ],
                'item_removed',
                'Item removed',
            );

            $this->activity->record('order.item_removed', $order, [
                'order_item_id' => $snapshot->id,
                'quantity' => $removeQty,
                'was_preparing' => $wasPreparing,
            ]);

            $this->notifyOrderModified($order, 'Item removed from order '.$order->order_number);
            $this->broadcasts->orderModified($order, 'item_removed', [
                'quantity_removed' => $removeQty,
            ]);

            if ($order->items()->count() === 0) {
                return $this->workflow->cancelEmptyOrder($order, $actor);
            }

            return $order->fresh(['items', 'payment', 'events', 'diningTable', 'tableSession']);
        });
    }

    public function addItem(
        Order $order,
        User $actor,
        string $menuItemId,
        int $quantity,
        ?string $notes = null,
        ?string $reason = null,
    ): Order {
        return DB::transaction(function () use ($order, $actor, $menuItemId, $quantity, $notes, $reason) {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->with('tenant')->firstOrFail();
            $this->assertModifiable($order);

            $before = [
                'subtotal' => (float) $order->subtotal,
                'tax' => (float) $order->tax,
                'total' => (float) $order->total,
            ];

            $priced = $this->workflow->priceLines([
                [
                    'menu_item_id' => $menuItemId,
                    'quantity' => $quantity,
                    'notes' => $notes,
                ],
            ], $order->tenant);

            $row = $priced['lines'][0];
            $item = OrderItem::query()->create([
                'tenant_id' => $order->tenant_id,
                'order_id' => $order->id,
                ...$row,
            ]);

            OrderItemAdjustment::query()->create([
                'tenant_id' => $order->tenant_id,
                'order_id' => $order->id,
                'order_item_id' => $item->id,
                'user_id' => $actor->id,
                'type' => OrderItemAdjustmentType::Add,
                'quantity_delta' => $quantity,
                'amount_delta' => (float) $row['line_total'],
                'reason' => $reason,
                'created_at' => now(),
            ]);

            $order->load('items');
            $after = $this->workflow->recalculateTotals($order);
            $this->syncPaymentAfterChange($order, $before['total'], $after['total']);

            $this->workflow->recordEvent(
                $order,
                $order->status,
                $order->status,
                $actor,
                [
                    'before' => $before,
                    'after' => $after,
                    'order_item_id' => $item->id,
                    'quantity_added' => $quantity,
                    'reason' => $reason,
                ],
                'item_added',
                'Item added',
            );

            $this->activity->record('order.item_added', $order, [
                'order_item_id' => $item->id,
                'quantity' => $quantity,
            ]);

            $this->notifyOrderModified($order, 'Item added to order '.$order->order_number);
            $this->broadcasts->orderModified($order, 'item_added', [
                'quantity_added' => $quantity,
            ]);

            if (in_array($order->status, [OrderStatus::Preparing, OrderStatus::Ready], true)) {
                $this->orderInventory->deductOrderItem($item, $actor);
            }

            return $order->fresh(['items', 'payment', 'events', 'diningTable', 'tableSession']);
        });
    }

    protected function notifyOrderModified(Order $order, string $body): void
    {
        $this->notifications->notifyRole(
            $order->tenant_id,
            [UserRole::Manager, UserRole::Admin, UserRole::SuperAdmin],
            NotificationType::OrderModified,
            'Order modified',
            $body,
            NotificationSeverity::Info,
            ['order_number' => $order->order_number],
            'order_modified:'.$order->id.':'.now()->timestamp,
            $order->id,
            $order->dining_table_id,
        );
    }

    protected function assertModifiable(Order $order): void
    {
        if (in_array($order->status, [OrderStatus::Delivered, OrderStatus::Cancelled], true)) {
            throw ValidationException::withMessages([
                'order' => ['This order can no longer be modified.'],
            ]);
        }
    }

    protected function syncPaymentAfterChange(Order $order, float $beforeTotal, float $afterTotal): void
    {
        $payment = $order->payment()->first();
        if (! $payment) {
            return;
        }

        $payment->amount = $afterTotal;

        if (
            in_array($payment->status, [PaymentStatus::Paid, PaymentStatus::RefundDue], true)
            && $afterTotal < $beforeTotal
        ) {
            $payment->status = PaymentStatus::RefundDue;
        }

        $payment->save();
    }
}
