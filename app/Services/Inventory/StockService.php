<?php

namespace App\Services\Inventory;

use App\Contracts\ActivityRecorder;
use App\Enums\StockMovementType;
use App\Models\InventoryItem;
use App\Models\MenuItem;
use App\Models\MenuItemIngredient;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockService
{
    public function __construct(
        protected ActivityRecorder $activity,
    ) {}

    /**
     * @param  array{
     *     user_id?: string|null,
     *     note?: string|null,
     *     unit_cost?: float|string|null,
     *     order_id?: string|null,
     *     order_item_id?: string|null,
     *     idempotency_key?: string|null,
     *     reverses_movement_id?: string|null
     * }  $context
     */
    public function adjust(
        InventoryItem $item,
        float|string $delta,
        StockMovementType $type,
        array $context = [],
    ): StockMovement {
        $delta = round((float) $delta, 3);
        $key = isset($context['idempotency_key']) && is_string($context['idempotency_key']) && $context['idempotency_key'] !== ''
            ? $context['idempotency_key']
            : null;

        return DB::transaction(function () use ($item, $delta, $type, $context, $key) {
            if ($key !== null) {
                $existing = StockMovement::query()
                    ->where('tenant_id', $item->tenant_id)
                    ->where('idempotency_key', $key)
                    ->first();

                if ($existing) {
                    return $existing;
                }
            }

            /** @var InventoryItem $locked */
            $locked = InventoryItem::query()
                ->whereKey($item->id)
                ->lockForUpdate()
                ->firstOrFail();

            $current = (float) $locked->current_quantity;
            $after = round($current + $delta, 3);

            $tenant = Tenant::query()->findOrFail($locked->tenant_id);
            if ($after < 0 && ! $tenant->allow_negative_stock) {
                throw ValidationException::withMessages([
                    'quantity' => ['Insufficient stock for this adjustment.'],
                ]);
            }

            $unitCost = array_key_exists('unit_cost', $context) && $context['unit_cost'] !== null
                ? round((float) $context['unit_cost'], 4)
                : null;

            $movement = StockMovement::query()->create([
                'tenant_id' => $locked->tenant_id,
                'inventory_item_id' => $locked->id,
                'type' => $type,
                'quantity_delta' => $delta,
                'quantity_after' => $after,
                'unit_cost' => $unitCost,
                'order_id' => $context['order_id'] ?? null,
                'order_item_id' => $context['order_item_id'] ?? null,
                'user_id' => $context['user_id'] ?? null,
                'note' => $context['note'] ?? null,
                'idempotency_key' => $key,
                'reverses_movement_id' => $context['reverses_movement_id'] ?? null,
            ]);

            $updates = ['current_quantity' => $after];
            if ($type === StockMovementType::Purchase && $unitCost !== null) {
                $updates['cost_per_unit'] = $unitCost;
            }

            $locked->forceFill($updates)->save();

            if ($tenant->auto_disable_menu_items) {
                $this->syncMenuAvailabilityForItem($locked);
            }

            $action = match ($type) {
                StockMovementType::Purchase => 'inventory.purchase',
                StockMovementType::Waste => 'inventory.waste',
                StockMovementType::Adjustment => 'inventory.adjust',
                default => null,
            };

            if ($action !== null) {
                $this->activity->record($action, $locked, [
                    'movement_id' => $movement->id,
                    'quantity_delta' => (float) $movement->quantity_delta,
                    'quantity_before' => $current,
                    'quantity_after' => $after,
                    'note' => $context['note'] ?? null,
                ]);
            }

            return $movement->fresh() ?? $movement;
        });
    }

    /**
     * @param  array{user_id?: string|null, note?: string|null, unit_cost?: float|string|null, idempotency_key?: string|null}  $context
     */
    public function purchase(InventoryItem $item, float|string $quantity, array $context = []): StockMovement
    {
        $qty = abs((float) $quantity);

        return $this->adjust($item, $qty, StockMovementType::Purchase, $context);
    }

    /**
     * @param  array{user_id?: string|null, note?: string|null, idempotency_key?: string|null}  $context
     */
    public function waste(InventoryItem $item, float|string $quantity, array $context = []): StockMovement
    {
        $qty = abs((float) $quantity);

        return $this->adjust($item, -$qty, StockMovementType::Waste, $context);
    }

    /**
     * Signed quantity delta with adjustment type.
     *
     * @param  array{user_id?: string|null, note?: string|null, idempotency_key?: string|null}  $context
     */
    public function manualAdjust(InventoryItem $item, float|string $delta, array $context = []): StockMovement
    {
        return $this->adjust($item, (float) $delta, StockMovementType::Adjustment, $context);
    }

    public function current(InventoryItem $item): float
    {
        return (float) $item->fresh()?->current_quantity;
    }

    public function ledgerSum(InventoryItem $item): float
    {
        return round((float) StockMovement::query()
            ->where('inventory_item_id', $item->id)
            ->sum('quantity_delta'), 3);
    }

    /**
     * @return array{available: bool, shortages: list<array{inventory_item_id: string, name: string, required: float, on_hand: float}>}
     */
    public function availabilityForMenuItem(MenuItem $menuItem, float|string $qty = 1): array
    {
        $servings = max(0.0, (float) $qty);
        $lines = MenuItemIngredient::query()
            ->with('inventoryItem')
            ->where('menu_item_id', $menuItem->id)
            ->get();

        $shortages = [];

        foreach ($lines as $line) {
            if ($line->is_optional) {
                continue;
            }

            $ingredient = $line->inventoryItem;
            if (! $ingredient || ! $ingredient->is_active) {
                $shortages[] = [
                    'inventory_item_id' => $line->inventory_item_id,
                    'name' => $ingredient?->name ?? 'unknown',
                    'required' => round((float) $line->quantity_per_serving * $servings, 4),
                    'on_hand' => 0.0,
                ];

                continue;
            }

            $required = round((float) $line->quantity_per_serving * $servings, 4);
            $onHand = (float) $ingredient->current_quantity;

            if ($onHand < $required) {
                $shortages[] = [
                    'inventory_item_id' => $ingredient->id,
                    'name' => $ingredient->name,
                    'required' => $required,
                    'on_hand' => $onHand,
                ];
            }
        }

        return [
            'available' => $shortages === [],
            'shortages' => $shortages,
        ];
    }

    public function syncMenuAvailabilityForItem(InventoryItem $item): void
    {
        $menuItemIds = MenuItemIngredient::query()
            ->where('inventory_item_id', $item->id)
            ->pluck('menu_item_id')
            ->unique()
            ->values();

        if ($menuItemIds->isEmpty()) {
            return;
        }

        $menuItems = MenuItem::query()
            ->whereIn('id', $menuItemIds)
            ->whereHas('ingredients')
            ->get();

        foreach ($menuItems as $menuItem) {
            $result = $this->availabilityForMenuItem($menuItem, 1);
            $shouldBeAvailable = $result['available'];

            if ((bool) $menuItem->is_available !== $shouldBeAvailable) {
                $menuItem->forceFill(['is_available' => $shouldBeAvailable])->save();
            }
        }
    }

    /**
     * @return Collection<int, InventoryItem>
     */
    public function lowStockItems(?Tenant $tenant = null): Collection
    {
        $query = InventoryItem::query()
            ->where('is_active', true)
            ->whereColumn('current_quantity', '<=', 'reorder_level')
            ->orderBy('name');

        if ($tenant) {
            $query->where('tenant_id', $tenant->id);
        }

        return $query->get();
    }

    /**
     * @return array{total: int, low_stock: int, out_of_stock: int, stock_value: float}
     */
    public function summary(?Tenant $tenant = null): array
    {
        $base = InventoryItem::query()->where('is_active', true);
        if ($tenant) {
            $base->where('tenant_id', $tenant->id);
        }

        $total = (clone $base)->count();
        $lowStock = (clone $base)->whereColumn('current_quantity', '<=', 'reorder_level')->count();
        $outOfStock = (clone $base)->where('current_quantity', '<=', 0)->count();
        $stockValue = (float) (clone $base)->selectRaw('COALESCE(SUM(current_quantity * cost_per_unit), 0) as value')->value('value');

        return [
            'total' => $total,
            'low_stock' => $lowStock,
            'out_of_stock' => $outOfStock,
            'stock_value' => round($stockValue, 4),
        ];
    }

    /**
     * Align current_quantity to ledger sum (ledger is source of truth).
     *
     * @return list<array{item_id: string, sku: string, stored: float, ledger: float, fixed: bool}>
     */
    public function reconcile(?Tenant $tenant = null, bool $fix = false, ?User $actor = null): array
    {
        $tenant ??= TenantContext::tenant();
        if (! $tenant) {
            return [];
        }

        $report = [];

        InventoryItem::query()
            ->where('tenant_id', $tenant->id)
            ->orderBy('sku')
            ->each(function (InventoryItem $item) use (&$report, $fix) {
                $stored = round((float) $item->current_quantity, 3);
                $ledger = $this->ledgerSum($item);
                $drift = round($stored - $ledger, 3);

                if (abs($drift) < 0.0005) {
                    return;
                }

                $fixed = false;
                if ($fix) {
                    // Set current to ledger without writing a movement that would change the sum.
                    // Write an adjustment of 0? Plan: treat ledger as source of truth — set current_quantity = sum(deltas).
                    // If we only update current_quantity, ledger stays correct and current matches.
                    // Prefer a zero-impact path: forceFill current to ledger (no movement) OR write adjustment that
                    // would double-count. Plan says: "set current_quantity = sum(deltas) via one adjustment if needed".
                    // That means write adjustment with delta = (ledger - stored) wait — if ledger is truth and stored
                    // differs, we should NOT add a movement (that changes ledger). Just set current = ledger.
                    $item->forceFill(['current_quantity' => $ledger])->save();
                    $fixed = true;
                }

                $report[] = [
                    'item_id' => $item->id,
                    'sku' => $item->sku,
                    'stored' => $stored,
                    'ledger' => $ledger,
                    'fixed' => $fixed,
                ];
            });

        return $report;
    }
}
