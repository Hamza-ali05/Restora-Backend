<?php

namespace App\Services;

use App\Contracts\ActivityRecorder;
use App\Enums\NotificationSeverity;
use App\Enums\NotificationType;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\RejectionReasonCode;
use App\Enums\SessionStatus;
use App\Enums\UserRole;
use App\Events\OrderCancelled;
use App\Models\MenuAddon;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemAddon;
use App\Models\OrderPayment;
use App\Models\OrderStatusEvent;
use App\Models\TableSession;
use App\Models\Tenant;
use App\Models\TenantPaymentMethod;
use App\Models\User;
use App\Services\Inventory\OrderInventoryService;
use App\Support\KitchenSla;
use App\Support\TaxRate;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderWorkflow
{
    public function __construct(
        protected TableSessionService $sessions,
        protected ActivityRecorder $activity,
        protected OrderInventoryService $orderInventory,
        protected NotificationService $notifications,
        protected SeatingEngine $seating,
        protected BroadcastDispatcher $broadcasts,
    ) {}

    /**
     * @param  list<array{menu_item_id?: string|null, menu_deal_id?: string|null, quantity: int, notes?: string|null, addon_ids?: list<string>, addon_quantities?: array<string, int>}>  $lines
     */
    public function place(
        TableSession $session,
        array $lines,
        TenantPaymentMethod $paymentMethod,
        ?string $notes = null,
        ?string $guestName = null,
        ?string $guestPhone = null,
    ): Order {
        $status = $session->status instanceof SessionStatus
            ? $session->status
            : SessionStatus::from((string) $session->status);

        if (! $status->allowsOrdering()) {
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

            $session->loadMissing('tenant');
            $taxPercent = (float) $paymentMethod->tax_rate_percent;
            $priced = $this->priceLines($lines, $session->tenant, $taxPercent);
            $orderNumber = $this->nextOrderNumber($session->tenant_id);

            $order = Order::query()->create([
                'tenant_id' => $session->tenant_id,
                'table_session_id' => $session->id,
                'dining_table_id' => $session->dining_table_id,
                'order_number' => $orderNumber,
                'status' => OrderStatus::Pending,
                'payment_method' => $paymentMethod->method,
                'subtotal' => $priced['subtotal'],
                'tax' => $priced['tax'],
                'tax_rate_percent' => $taxPercent,
                'total' => $priced['total'],
                'currency' => 'PKR',
                'notes' => $notes,
                'estimated_minutes' => $priced['max_prep'] + 8,
            ]);

            foreach ($priced['lines'] as $row) {
                $addons = $row['addons'] ?? [];
                unset($row['addons']);
                $orderItem = OrderItem::query()->create([
                    'tenant_id' => $session->tenant_id,
                    'order_id' => $order->id,
                    ...$row,
                ]);
                foreach ($addons as $addonRow) {
                    OrderItemAddon::query()->create([
                        'tenant_id' => $session->tenant_id,
                        'order_item_id' => $orderItem->id,
                        'menu_addon_id' => $addonRow['menu_addon_id'],
                        'name' => $addonRow['name'],
                        'quantity' => $addonRow['quantity'],
                        'unit_price' => $addonRow['unit_price'],
                    ]);
                }
            }

            $settlesNow = PaymentMethod::tryFrom($paymentMethod->method)?->settlesImmediately() ?? false;
            OrderPayment::query()->create([
                'tenant_id' => $session->tenant_id,
                'order_id' => $order->id,
                'method' => $paymentMethod->method,
                'amount' => $priced['total'],
                'currency' => 'PKR',
                'status' => $settlesNow ? PaymentStatus::Paid : PaymentStatus::Pending,
                'reference' => strtoupper(substr($paymentMethod->method, 0, 3)).'-'.substr($order->id, 0, 8),
                'paid_at' => $settlesNow ? now() : null,
            ]);

            $this->recordEvent($order, null, OrderStatus::Pending, null, [
                'estimated_minutes' => $order->estimated_minutes,
            ]);

            $this->sessions->syncFromOrder($order->fresh(), 'placed');

            $this->notifications->notifyRole(
                $session->tenant_id,
                [UserRole::Manager, UserRole::Admin, UserRole::SuperAdmin],
                NotificationType::NewOrderPending,
                'New order pending',
                'Order '.$order->order_number.' awaits confirmation.',
                NotificationSeverity::Info,
                ['order_number' => $order->order_number],
                'new_order_pending:'.$order->id,
                $order->id,
                $order->dining_table_id,
            );

            $this->broadcasts->orderPlaced($order);

            $this->activity->record('order.placed', $order, [
                'actor_role' => 'guest',
                'actor_name' => $session->guest_name ?: 'Guest',
                'table_session_id' => $session->id,
                'item_count' => count($priced['lines']),
                'total' => $order->total,
            ]);

            return $order->load(['items', 'payment', 'events', 'diningTable', 'tableSession']);
        });
    }

    /**
     * @param  array{rejection_reason_code?: string|null, rejection_note?: string|null}  $context
     */
    public function transition(Order $order, OrderStatus $to, User $actor, array $context = []): Order
    {
        return DB::transaction(function () use ($order, $to, $actor, $context) {
            $from = $order->status instanceof OrderStatus
                ? $order->status
                : OrderStatus::from((string) $order->status);
            $this->assertTransition($from, $to, $actor->role);

            if ($to === OrderStatus::Cancelled) {
                $code = $context['rejection_reason_code'] ?? null;
                if (! is_string($code) || $code === '') {
                    throw ValidationException::withMessages([
                        'rejection_reason_code' => ['A rejection reason is required to unapprove an order.'],
                    ]);
                }
                $reason = RejectionReasonCode::from($code);
                $order->fill([
                    'rejection_reason_code' => $reason,
                    'rejection_note' => $context['rejection_note'] ?? null,
                ]);
            }

            $fromValue = $from->value;
            $order->status = $to;

            if ($to === OrderStatus::Accepted) {
                $order->loadMissing('tenant');
                $confirmedAt = now();
                $order->fill([
                    'confirmed_at' => $confirmedAt,
                    'confirmed_by' => $actor->id,
                    'sla_due_at' => $confirmedAt->copy()->addMinutes(KitchenSla::minutes($order->tenant)),
                    'estimated_minutes' => max(10, (int) $order->estimated_minutes - 2),
                ]);
            } elseif ($to === OrderStatus::Preparing) {
                $order->fill([
                    'preparing_at' => now(),
                    'kitchen_started_at' => $order->kitchen_started_at ?? now(),
                    'sla_breached_at' => null,
                    'prepared_by' => $actor->id,
                ]);
            } elseif ($to === OrderStatus::Ready) {
                $order->fill([
                    'ready_at' => now(),
                    'prepared_by' => $actor->id,
                    'estimated_minutes' => 5,
                ]);
            } elseif ($to === OrderStatus::Delivered) {
                $order->fill([
                    'delivered_at' => now(),
                    'delivered_by' => $actor->id,
                    'estimated_minutes' => 0,
                ]);
            } elseif ($to === OrderStatus::Cancelled) {
                $order->fill([
                    'cancelled_at' => now(),
                    'estimated_minutes' => 0,
                ]);
            }

            $order->save();

            $meta = [];
            if ($to === OrderStatus::Cancelled) {
                $meta = [
                    'rejection_reason_code' => $order->rejection_reason_code?->value,
                    'rejection_note' => $order->rejection_note,
                ];
            }

            $this->recordEvent($order, $from, $to, $actor, $meta);

            $event = match ($to) {
                OrderStatus::Accepted => 'accepted',
                OrderStatus::Preparing => 'preparing',
                OrderStatus::Ready => 'ready',
                OrderStatus::Delivered => 'delivered',
                default => null,
            };

            if ($event !== null) {
                $this->sessions->syncFromOrder($order->fresh(['tableSession']), $event);
            }

            if ($to === OrderStatus::Preparing) {
                $this->orderInventory->deductOrder(
                    $order->fresh(['items', 'tenant']) ?? $order,
                    $actor,
                );
                $this->activity->record('order.kitchen_started', $order, [
                    'kitchen_started_at' => $order->kitchen_started_at?->toIso8601String(),
                ]);
            }

            if ($to === OrderStatus::Ready) {
                $this->notifyOrderReady($order);
                $this->activity->record('order.ready', $order, [
                    'ready_at' => $order->ready_at?->toIso8601String(),
                ]);
            }

            if ($to === OrderStatus::Delivered) {
                $this->activity->record('order.delivered', $order, [
                    'delivered_at' => $order->delivered_at?->toIso8601String(),
                    'delivered_by' => $actor->id,
                ]);
                $this->seating->reassign();
            }

            if ($to === OrderStatus::Accepted) {
                $this->activity->record('order.confirmed', $order, [
                    'confirmed_at' => $order->confirmed_at?->toIso8601String(),
                    'sla_due_at' => $order->sla_due_at?->toIso8601String(),
                ]);
            } elseif ($to === OrderStatus::Cancelled) {
                $this->activity->record('order.unapproved', $order, [
                    'rejection_reason_code' => $order->rejection_reason_code?->value,
                    'rejection_note' => $order->rejection_note,
                ]);

                $wasPreparing = in_array($from, [OrderStatus::Preparing, OrderStatus::Ready], true);
                OrderCancelled::dispatch(
                    $order->fresh(['items']) ?? $order,
                    $wasPreparing,
                    $actor,
                );
            }

            $this->broadcasts->orderStatusChanged($order, $fromValue);

            return $order->fresh(['items', 'payment', 'events', 'diningTable', 'tableSession']);
        });
    }

    protected function notifyOrderReady(Order $order): void
    {
        $this->notifications->notifyRole(
            $order->tenant_id,
            [UserRole::Manager, UserRole::Admin, UserRole::SuperAdmin],
            NotificationType::OrderReady,
            'Order ready',
            'Order '.$order->order_number.' is ready for delivery.',
            NotificationSeverity::Info,
            ['order_number' => $order->order_number],
            'order_ready:'.$order->id,
            $order->id,
            $order->dining_table_id,
        );
    }

    /**
     * Cancel when the last item was removed via modification.
     */
    public function cancelEmptyOrder(Order $order, User $actor): Order
    {
        return DB::transaction(function () use ($order, $actor) {
            if (in_array($order->status, [OrderStatus::Delivered, OrderStatus::Cancelled], true)) {
                return $order->fresh(['items', 'payment', 'events', 'diningTable', 'tableSession']);
            }

            $from = $order->status instanceof OrderStatus
                ? $order->status
                : OrderStatus::from((string) $order->status);
            $order->fill([
                'status' => OrderStatus::Cancelled,
                'cancelled_at' => now(),
                'estimated_minutes' => 0,
                'rejection_reason_code' => RejectionReasonCode::InvalidOrder,
                'rejection_note' => 'All items removed',
            ])->save();

            $this->recordEvent($order, $from, OrderStatus::Cancelled, $actor, [
                'rejection_reason_code' => RejectionReasonCode::InvalidOrder->value,
                'rejection_note' => 'All items removed',
                'cause' => 'empty_order',
            ]);

            $this->activity->record('order.unapproved', $order, [
                'cause' => 'empty_order',
            ]);

            $wasPreparing = in_array($from, [OrderStatus::Preparing, OrderStatus::Ready], true);
            OrderCancelled::dispatch(
                $order->fresh(['items']) ?? $order,
                $wasPreparing,
                $actor,
            );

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

    /**
     * @param  list<array{menu_item_id?: string|null, menu_deal_id?: string|null, quantity: int, notes?: string|null, addon_ids?: list<string>, addon_quantities?: array<string, int>}>  $lines
     * @return array{
     *   lines: list<array{menu_item_id: ?string, menu_deal_id: ?string, name: string, quantity: int, unit_price: float|string, line_total: float, notes: ?string, addons?: list<array{menu_addon_id: string, name: string, unit_price: float}>}>,
     *   subtotal: float,
     *   tax: float,
     *   total: float,
     *   max_prep: int
     * }
     */
    public function priceLines(array $lines, ?Tenant $tenant = null, ?float $taxPercent = null): array
    {
        $menuIds = array_values(array_filter(array_column($lines, 'menu_item_id')));
        $dealIds = array_values(array_filter(array_column($lines, 'menu_deal_id')));

        $menuItems = $menuIds === []
            ? collect()
            : MenuItem::query()
                ->whereIn('id', $menuIds)
                ->where('is_available', true)
                ->with(['addons' => fn ($q) => $q->where('is_available', true)])
                ->get()
                ->keyBy('id');

        $deals = $dealIds === []
            ? collect()
            : MenuDeal::query()
                ->whereIn('id', $dealIds)
                ->where('is_available', true)
                ->with(['items' => fn ($q) => $q->where('is_available', true)])
                ->get()
                ->keyBy('id');

        $subtotal = 0.0;
        $maxPrep = 12;
        $normalized = [];

        foreach ($lines as $line) {
            $dealId = $line['menu_deal_id'] ?? null;
            $itemId = $line['menu_item_id'] ?? null;
            $qty = max(1, (int) $line['quantity']);

            if (is_string($dealId) && $dealId !== '') {
                $deal = $deals->get($dealId);
                if (! $deal || $deal->items->count() < 2) {
                    throw ValidationException::withMessages([
                        'items' => ['One or more deals are unavailable.'],
                    ]);
                }

                $unitPrice = (float) $deal->price;
                $lineTotal = round($unitPrice * $qty, 2);
                $subtotal += $lineTotal;
                $maxPrep = max(
                    $maxPrep,
                    (int) $deal->items->max(fn (MenuItem $item) => (int) $item->prep_minutes) ?: 12
                );

                $includes = $deal->items->pluck('name')->implode(', ');
                $guestNotes = trim((string) ($line['notes'] ?? ''));
                $notes = $guestNotes !== ''
                    ? $guestNotes.' · Includes: '.$includes
                    : 'Includes: '.$includes;

                $normalized[] = [
                    'menu_item_id' => null,
                    'menu_deal_id' => $deal->id,
                    'name' => $deal->name,
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'line_total' => $lineTotal,
                    'notes' => $notes,
                    'addons' => [],
                ];

                continue;
            }

            $item = $menuItems->get($itemId);
            if (! $item) {
                throw ValidationException::withMessages([
                    'items' => ['One or more menu items are unavailable.'],
                ]);
            }

            $unitPrice = $item->effectivePrice();
            $allowedAddonIds = $item->addons->pluck('id')->all();
            $requestedAddonIds = array_values(array_unique(array_filter(
                $line['addon_ids'] ?? [],
                fn ($id) => is_string($id) && $id !== ''
            )));

            $addonRows = [];
            $addonsTotal = 0.0;
            if ($requestedAddonIds !== []) {
                $invalid = array_diff($requestedAddonIds, $allowedAddonIds);
                if ($invalid !== []) {
                    throw ValidationException::withMessages([
                        'items' => ['One or more addons are not offered with this item.'],
                    ]);
                }

                $addons = MenuAddon::query()
                    ->whereIn('id', $requestedAddonIds)
                    ->where('is_available', true)
                    ->get()
                    ->keyBy('id');

                foreach ($requestedAddonIds as $addonId) {
                    $addon = $addons->get($addonId);
                    if (! $addon) {
                        throw ValidationException::withMessages([
                            'items' => ['One or more addons are unavailable.'],
                        ]);
                    }
                    $addonPrice = (float) $addon->price;
                    $addonQty = max(1, min(10, (int) ($line['addon_quantities'][$addonId] ?? 1)));
                    $addonsTotal += $addonPrice * $addonQty;
                    $addonRows[] = [
                        'menu_addon_id' => $addon->id,
                        'name' => $addon->name,
                        'quantity' => $addonQty,
                        'unit_price' => $addonPrice,
                    ];
                }
            }

            $lineTotal = round(($unitPrice + $addonsTotal) * $qty, 2);
            $subtotal += $lineTotal;
            $maxPrep = max($maxPrep, (int) $item->prep_minutes);

            $normalized[] = [
                'menu_item_id' => $item->id,
                'menu_deal_id' => null,
                'name' => $item->name,
                'quantity' => $qty,
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
                'notes' => $line['notes'] ?? null,
                'addons' => $addonRows,
            ];
        }

        $tax = round($subtotal * (($taxPercent ?? TaxRate::for($tenant)) / 100), 2);
        $total = round($subtotal + $tax, 2);

        return [
            'lines' => $normalized,
            'subtotal' => round($subtotal, 2),
            'tax' => $tax,
            'total' => $total,
            'max_prep' => $maxPrep,
        ];
    }

    /**
     * Recalculate order money fields from current line items.
     *
     * @return array{subtotal: float, tax: float, total: float}
     */
    public function recalculateTotals(Order $order): array
    {
        $order->loadMissing(['items', 'tenant']);
        $subtotal = round((float) $order->items->sum(fn (OrderItem $item) => (float) $item->line_total), 2);
        $rate = $order->tax_rate_percent !== null ? (float) $order->tax_rate_percent : TaxRate::for($order->tenant);
        $tax = round($subtotal * ($rate / 100), 2);
        $total = round($subtotal + $tax, 2);

        $order->fill([
            'subtotal' => $subtotal,
            'tax' => $tax,
            'total' => $total,
        ])->save();

        return compact('subtotal', 'tax', 'total');
    }

    protected function assertTransition(OrderStatus $from, OrderStatus $to, UserRole $role): void
    {
        $allowed = match ($role) {
            UserRole::Manager, UserRole::SuperAdmin, UserRole::Admin => [
                OrderStatus::Pending->value => [OrderStatus::Accepted, OrderStatus::Cancelled],
                OrderStatus::Accepted->value => [OrderStatus::Preparing, OrderStatus::Cancelled],
                OrderStatus::Preparing->value => [OrderStatus::Ready, OrderStatus::Cancelled],
                OrderStatus::Ready->value => [OrderStatus::Delivered, OrderStatus::Cancelled],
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
    public function recordEvent(
        Order $order,
        ?OrderStatus $from,
        OrderStatus $to,
        ?User $actor,
        array $meta = [],
        string $type = 'status_change',
        ?string $label = null,
    ): void {
        OrderStatusEvent::query()->create([
            'tenant_id' => $order->tenant_id,
            'order_id' => $order->id,
            'type' => $type,
            'from_status' => $from?->value,
            'to_status' => $to->value,
            'label' => $label ?? $to->label($order),
            'actor_id' => $actor?->id,
            'actor_role' => $actor?->role->value,
            'meta' => $meta ?: null,
            'happened_at' => now(),
        ]);
    }

    protected function nextOrderNumber(string $tenantId): string
    {
        // PostgreSQL forbids FOR UPDATE with aggregates; serialize on the tenant row instead.
        Tenant::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
        $count = Order::query()->where('tenant_id', $tenantId)->count();

        return 'ORD-'.str_pad((string) ($count + 1), 4, '0', STR_PAD_LEFT);
    }
}
