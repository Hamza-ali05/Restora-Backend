<?php

namespace App\Services\Inventory;

use App\Contracts\ActivityRecorder;
use App\Enums\InventoryDeductionMode;
use App\Enums\StockMovementType;
use App\Events\InventoryLow;
use App\Models\InventoryItem;
use App\Models\MenuItemIngredient;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrderInventoryService
{
    public function __construct(
        protected StockService $stock,
        protected ActivityRecorder $activity,
    ) {}

    /**
     * @return list<StockMovement>
     */
    public function deductOrder(Order $order, ?User $actor = null): array
    {
        $tenant = $this->tenantFor($order);
        if ($this->mode($tenant) !== InventoryDeductionMode::OnPreparing) {
            return [];
        }

        $movements = [];
        foreach ($order->items()->get() as $item) {
            $movements = [...$movements, ...$this->deductOrderItem($item, $actor)];
        }

        return $movements;
    }

    /**
     * @return list<StockMovement>
     */
    public function deductOrderItem(OrderItem $item, ?User $actor = null): array
    {
        if (! $item->menu_item_id) {
            return [];
        }

        $tenant = Tenant::query()->findOrFail($item->tenant_id);
        if ($this->mode($tenant) !== InventoryDeductionMode::OnPreparing) {
            return [];
        }

        $lines = MenuItemIngredient::query()
            ->with('inventoryItem')
            ->where('menu_item_id', $item->menu_item_id)
            ->where('is_optional', false)
            ->get();

        $movements = [];
        $anyApplied = false;

        foreach ($lines as $line) {
            $ingredient = $line->inventoryItem;
            if (! $ingredient) {
                continue;
            }

            $qty = round((float) $line->quantity_per_serving * (int) $item->quantity, 3);
            if ($qty <= 0) {
                continue;
            }

            $before = (float) $ingredient->current_quantity;
            $movement = $this->stock->adjust($ingredient, -$qty, StockMovementType::Usage, [
                'order_id' => $item->order_id,
                'order_item_id' => $item->id,
                'user_id' => $actor?->id,
                'note' => 'Auto usage on preparing',
                'idempotency_key' => "order_item:{$item->id}:usage:{$ingredient->id}",
            ]);

            $movements[] = $movement;
            $anyApplied = true;
            $this->maybeEmitLowStock($ingredient->fresh() ?? $ingredient, $before, (float) $movement->quantity_after);
        }

        if ($anyApplied && ! $item->usage_logged) {
            $item->forceFill(['usage_logged' => true])->save();
        }

        return $movements;
    }

    /**
     * @param  list<array{inventory_item_id: string, quantity: float|int|string, note?: string|null}>  $lines
     * @return array{movements: list<StockMovement>, additional: bool}
     */
    public function logManualUsage(Order $order, array $lines, User $actor, ?string $idempotencyKey = null): array
    {
        $hasAuto = StockMovement::query()
            ->where('order_id', $order->id)
            ->where('type', StockMovementType::Usage)
            ->where('idempotency_key', 'like', 'order_item:%:usage:%')
            ->exists();

        $batch = $idempotencyKey ?: (string) Str::uuid();
        $movements = [];

        foreach ($lines as $index => $line) {
            $item = InventoryItem::query()
                ->where('tenant_id', $order->tenant_id)
                ->whereKey($line['inventory_item_id'])
                ->first();

            if (! $item) {
                throw ValidationException::withMessages([
                    "lines.{$index}.inventory_item_id" => ['Inventory item not found for this restaurant.'],
                ]);
            }

            $qty = round(abs((float) $line['quantity']), 3);
            if ($qty <= 0) {
                throw ValidationException::withMessages([
                    "lines.{$index}.quantity" => ['Quantity must be greater than zero.'],
                ]);
            }

            $before = (float) $item->current_quantity;
            $movement = $this->stock->adjust($item, -$qty, StockMovementType::Usage, [
                'order_id' => $order->id,
                'user_id' => $actor->id,
                'note' => $line['note'] ?? 'Kitchen manual usage',
                'idempotency_key' => "order:{$order->id}:manual:{$batch}:{$item->id}",
            ]);

            $movements[] = $movement;
            $this->maybeEmitLowStock($item->fresh() ?? $item, $before, (float) $movement->quantity_after);
        }

        // Mark all current lines as usage_logged when kitchen logs against the order.
        OrderItem::query()
            ->where('order_id', $order->id)
            ->update(['usage_logged' => true]);

        $this->activity->record('inventory.usage_logged', $order, [
            'lines_count' => count($lines),
            'movement_ids' => collect($movements)->pluck('id')->all(),
            'additional' => $hasAuto,
        ]);

        return [
            'movements' => $movements,
            'additional' => $hasAuto,
        ];
    }

    /**
     * @return list<array{inventory_item_id: string, name: string, sku: string, unit: string, suggested_quantity: float}>
     */
    public function usageSuggestions(Order $order): array
    {
        $suggestions = [];

        foreach ($order->items()->with('menuItem')->get() as $orderItem) {
            if (! $orderItem->menu_item_id) {
                continue;
            }

            $recipe = MenuItemIngredient::query()
                ->with('inventoryItem')
                ->where('menu_item_id', $orderItem->menu_item_id)
                ->where('is_optional', false)
                ->get();

            foreach ($recipe as $line) {
                $ingredient = $line->inventoryItem;
                if (! $ingredient) {
                    continue;
                }

                $needed = round((float) $line->quantity_per_serving * (int) $orderItem->quantity, 3);
                $already = abs((float) StockMovement::query()
                    ->where('order_item_id', $orderItem->id)
                    ->where('inventory_item_id', $ingredient->id)
                    ->where('type', StockMovementType::Usage)
                    ->sum('quantity_delta'));

                $remaining = round(max(0, $needed - $already), 3);
                if ($remaining <= 0) {
                    continue;
                }

                $key = $ingredient->id;
                if (! isset($suggestions[$key])) {
                    $suggestions[$key] = [
                        'inventory_item_id' => $ingredient->id,
                        'name' => $ingredient->name,
                        'sku' => $ingredient->sku,
                        'unit' => $ingredient->unit instanceof \BackedEnum ? $ingredient->unit->value : (string) $ingredient->unit,
                        'suggested_quantity' => 0.0,
                    ];
                }
                $suggestions[$key]['suggested_quantity'] = round(
                    $suggestions[$key]['suggested_quantity'] + $remaining,
                    3
                );
            }
        }

        return array_values($suggestions);
    }

    /**
     * @param  array<string, mixed>  $orderItemAttributes
     * @return list<StockMovement>
     */
    public function undoOrderItem(
        Order $order,
        array $orderItemAttributes,
        int $removeQty,
        bool $wasPreparing,
        ?User $actor = null,
    ): array {
        $orderItemId = $orderItemAttributes['id'] ?? null;
        if (! is_string($orderItemId) || $orderItemId === '') {
            return [];
        }

        $originalQty = max(1, (int) ($orderItemAttributes['quantity'] ?? $removeQty));
        $ratio = min(1.0, $removeQty / $originalQty);

        $usages = StockMovement::query()
            ->where('order_item_id', $orderItemId)
            ->where('type', StockMovementType::Usage)
            ->orderBy('created_at')
            ->get();

        if ($usages->isEmpty()) {
            return [];
        }

        $movements = [];

        foreach ($usages as $usage) {
            $originalUsage = abs((float) $usage->quantity_delta);
            $alreadyUndone = abs((float) StockMovement::query()
                ->where('reverses_movement_id', $usage->id)
                ->where('type', StockMovementType::Reversal)
                ->sum('quantity_delta'));
            $remaining = round($originalUsage - $alreadyUndone, 3);
            if ($remaining <= 0) {
                continue;
            }

            $undoQty = round(min($remaining, $originalUsage * $ratio), 3);
            if ($undoQty <= 0) {
                continue;
            }

            $ingredient = InventoryItem::query()->find($usage->inventory_item_id);
            if (! $ingredient) {
                continue;
            }

            // Suffix keeps partial undos unique under the unique idempotency index.
            $seq = (string) Str::uuid();

            if ($wasPreparing) {
                // Reclassify: restore then waste so net stock stays consumed and reports show waste.
                $this->stock->adjust($ingredient, $undoQty, StockMovementType::Reversal, [
                    'order_id' => $order->id,
                    'order_item_id' => $orderItemId,
                    'user_id' => $actor?->id,
                    'note' => 'Reclass usage before waste',
                    'idempotency_key' => "order_item:{$orderItemId}:waste-rev:{$ingredient->id}:{$usage->id}:{$seq}",
                    'reverses_movement_id' => $usage->id,
                ]);

                $before = (float) ($ingredient->fresh()?->current_quantity ?? $ingredient->current_quantity);
                $waste = $this->stock->adjust($ingredient, -$undoQty, StockMovementType::Waste, [
                    'order_id' => $order->id,
                    'order_item_id' => $orderItemId,
                    'user_id' => $actor?->id,
                    'note' => 'Waste on removal while preparing',
                    'idempotency_key' => "order_item:{$orderItemId}:waste:{$ingredient->id}:{$usage->id}:{$seq}",
                    'reverses_movement_id' => $usage->id,
                ]);
                $movements[] = $waste;
                $this->maybeEmitLowStock($ingredient->fresh() ?? $ingredient, $before, (float) $waste->quantity_after);
            } else {
                $reversal = $this->stock->adjust($ingredient, $undoQty, StockMovementType::Reversal, [
                    'order_id' => $order->id,
                    'order_item_id' => $orderItemId,
                    'user_id' => $actor?->id,
                    'note' => 'Reversal on removal before preparing',
                    'idempotency_key' => "order_item:{$orderItemId}:reversal:{$ingredient->id}:{$usage->id}:{$seq}",
                    'reverses_movement_id' => $usage->id,
                ]);
                $movements[] = $reversal;
            }
        }

        return $movements;
    }

    /**
     * @return list<StockMovement>
     */
    public function undoOrder(Order $order, bool $wasPreparing, ?User $actor = null): array
    {
        $movements = [];

        // Prefer live items; for empty cancelled orders also scan usage by order_id.
        $itemIds = $order->items()->pluck('id');
        if ($itemIds->isEmpty()) {
            $itemIds = StockMovement::query()
                ->where('order_id', $order->id)
                ->where('type', StockMovementType::Usage)
                ->whereNotNull('order_item_id')
                ->pluck('order_item_id')
                ->unique()
                ->values();
        }

        foreach ($itemIds as $itemId) {
            $attrs = ['id' => $itemId, 'quantity' => 1];
            $live = OrderItem::query()->find($itemId);
            if ($live) {
                $attrs = $live->attributesToArray();
            } else {
                $usage = StockMovement::query()
                    ->where('order_item_id', $itemId)
                    ->where('type', StockMovementType::Usage)
                    ->first();
                // Full undo when line already gone.
                $attrs['quantity'] = 1;
            }

            $removeQty = (int) ($attrs['quantity'] ?? 1);
            $movements = [
                ...$movements,
                ...$this->undoOrderItem($order, $attrs, max(1, $removeQty), $wasPreparing, $actor),
            ];
        }

        return $movements;
    }

    public function maybeEmitLowStock(InventoryItem $item, float $before, float $after): void
    {
        $reorder = (float) $item->reorder_level;
        if ($before > $reorder && $after <= $reorder) {
            InventoryLow::dispatch($item, $after, $reorder);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function usageReport(?Carbon $from, ?Carbon $to, string $group = 'item'): array
    {
        $query = StockMovement::query()
            ->with('inventoryItem')
            ->whereIn('type', [
                StockMovementType::Usage,
                StockMovementType::Waste,
                StockMovementType::Reversal,
            ]);

        if ($from) {
            $query->where('created_at', '>=', $from->startOfDay());
        }
        if ($to) {
            $query->where('created_at', '<=', $to->endOfDay());
        }

        $rows = $query->orderBy('created_at')->get();

        if ($group === 'day') {
            $buckets = [];
            foreach ($rows as $row) {
                $day = $row->created_at?->toDateString() ?? 'unknown';
                if (! isset($buckets[$day])) {
                    $buckets[$day] = [
                        'day' => $day,
                        'usage_qty' => 0.0,
                        'waste_qty' => 0.0,
                        'reversal_qty' => 0.0,
                        'cost' => 0.0,
                    ];
                }
                $abs = abs((float) $row->quantity_delta);
                $cost = $abs * (float) ($row->unit_cost ?? $row->inventoryItem?->cost_per_unit ?? 0);
                match ($row->type) {
                    StockMovementType::Usage => $buckets[$day]['usage_qty'] += $abs,
                    StockMovementType::Waste => $buckets[$day]['waste_qty'] += $abs,
                    StockMovementType::Reversal => $buckets[$day]['reversal_qty'] += $abs,
                    default => null,
                };
                $buckets[$day]['cost'] += $cost;
            }

            return array_values(array_map(function (array $b) {
                $b['usage_qty'] = round($b['usage_qty'], 3);
                $b['waste_qty'] = round($b['waste_qty'], 3);
                $b['reversal_qty'] = round($b['reversal_qty'], 3);
                $b['cost'] = round($b['cost'], 4);

                return $b;
            }, $buckets));
        }

        $buckets = [];
        foreach ($rows as $row) {
            $id = $row->inventory_item_id;
            if (! isset($buckets[$id])) {
                $buckets[$id] = [
                    'inventory_item_id' => $id,
                    'name' => $row->inventoryItem?->name,
                    'sku' => $row->inventoryItem?->sku,
                    'usage_qty' => 0.0,
                    'waste_qty' => 0.0,
                    'reversal_qty' => 0.0,
                    'cost' => 0.0,
                ];
            }
            $abs = abs((float) $row->quantity_delta);
            $cost = $abs * (float) ($row->unit_cost ?? $row->inventoryItem?->cost_per_unit ?? 0);
            match ($row->type) {
                StockMovementType::Usage => $buckets[$id]['usage_qty'] += $abs,
                StockMovementType::Waste => $buckets[$id]['waste_qty'] += $abs,
                StockMovementType::Reversal => $buckets[$id]['reversal_qty'] += $abs,
                default => null,
            };
            $buckets[$id]['cost'] += $cost;
        }

        return array_values(array_map(function (array $b) {
            $b['usage_qty'] = round($b['usage_qty'], 3);
            $b['waste_qty'] = round($b['waste_qty'], 3);
            $b['reversal_qty'] = round($b['reversal_qty'], 3);
            $b['cost'] = round($b['cost'], 4);

            return $b;
        }, $buckets));
    }

    protected function tenantFor(Order $order): Tenant
    {
        return $order->relationLoaded('tenant') && $order->tenant
            ? $order->tenant
            : Tenant::query()->findOrFail($order->tenant_id);
    }

    protected function mode(Tenant $tenant): InventoryDeductionMode
    {
        $mode = $tenant->inventory_deduction_mode;
        if ($mode instanceof InventoryDeductionMode) {
            return $mode;
        }

        $fallback = (string) config('restora.inventory.deduction_mode', InventoryDeductionMode::OnPreparing->value);

        return InventoryDeductionMode::tryFrom($fallback) ?? InventoryDeductionMode::OnPreparing;
    }
}
