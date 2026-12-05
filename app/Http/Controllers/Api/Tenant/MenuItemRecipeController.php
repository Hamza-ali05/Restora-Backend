<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Contracts\ActivityRecorder;
use App\Http\Controllers\Controller;
use App\Models\InventoryItem;
use App\Models\MenuItem;
use App\Models\MenuItemIngredient;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MenuItemRecipeController extends Controller
{
    public function __construct(
        protected ActivityRecorder $activity,
    ) {}

    public function show(MenuItem $menuItem): JsonResponse
    {
        $lines = MenuItemIngredient::query()
            ->with('inventoryItem')
            ->where('menu_item_id', $menuItem->id)
            ->orderBy('created_at')
            ->get();

        return response()->json([
            'menu_item_id' => $menuItem->id,
            'ingredients' => $lines->map(fn (MenuItemIngredient $line) => $this->linePayload($line))->values(),
        ]);
    }

    public function update(Request $request, MenuItem $menuItem): JsonResponse
    {
        $data = $request->validate([
            'ingredients' => ['present', 'array'],
            'ingredients.*.inventory_item_id' => ['required', 'uuid'],
            'ingredients.*.quantity_per_serving' => ['required', 'numeric', 'gt:0'],
            'ingredients.*.is_optional' => ['sometimes', 'boolean'],
        ]);

        $ids = collect($data['ingredients'])->pluck('inventory_item_id');
        if ($ids->count() !== $ids->unique()->count()) {
            throw ValidationException::withMessages([
                'ingredients' => ['Duplicate inventory items are not allowed in a recipe.'],
            ]);
        }

        $tenantId = TenantContext::id();
        $validCount = InventoryItem::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $ids->all())
            ->count();

        if ($validCount !== $ids->count()) {
            throw ValidationException::withMessages([
                'ingredients' => ['One or more inventory items are invalid for this tenant.'],
            ]);
        }

        $before = MenuItemIngredient::query()
            ->where('menu_item_id', $menuItem->id)
            ->get()
            ->map(fn (MenuItemIngredient $line) => [
                'inventory_item_id' => $line->inventory_item_id,
                'quantity_per_serving' => (float) $line->quantity_per_serving,
                'is_optional' => (bool) $line->is_optional,
            ])
            ->values()
            ->all();

        $lines = DB::transaction(function () use ($menuItem, $data, $tenantId) {
            MenuItemIngredient::query()->where('menu_item_id', $menuItem->id)->delete();

            foreach ($data['ingredients'] as $row) {
                MenuItemIngredient::query()->create([
                    'tenant_id' => $tenantId,
                    'menu_item_id' => $menuItem->id,
                    'inventory_item_id' => $row['inventory_item_id'],
                    'quantity_per_serving' => $row['quantity_per_serving'],
                    'is_optional' => (bool) ($row['is_optional'] ?? false),
                ]);
            }

            return MenuItemIngredient::query()
                ->with('inventoryItem')
                ->where('menu_item_id', $menuItem->id)
                ->orderBy('created_at')
                ->get();
        });

        $after = $lines->map(fn (MenuItemIngredient $line) => [
            'inventory_item_id' => $line->inventory_item_id,
            'quantity_per_serving' => (float) $line->quantity_per_serving,
            'is_optional' => (bool) $line->is_optional,
        ])->values()->all();

        $this->activity->record('recipe.updated', $menuItem, [
            'before' => $before,
            'after' => $after,
        ]);

        return response()->json([
            'menu_item_id' => $menuItem->id,
            'ingredients' => $lines->map(fn (MenuItemIngredient $line) => $this->linePayload($line))->values(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function linePayload(MenuItemIngredient $line): array
    {
        $item = $line->inventoryItem;

        return [
            'id' => $line->id,
            'inventory_item_id' => $line->inventory_item_id,
            'name' => $item?->name,
            'sku' => $item?->sku,
            'unit' => $item?->unit instanceof \BackedEnum ? $item->unit->value : $item?->unit,
            'quantity_per_serving' => (float) $line->quantity_per_serving,
            'is_optional' => (bool) $line->is_optional,
        ];
    }
}
