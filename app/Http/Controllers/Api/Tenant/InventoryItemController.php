<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Enums\StockMovementType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StoreInventoryItemRequest;
use App\Http\Requests\Tenant\UpdateInventoryItemRequest;
use App\Models\InventoryItem;
use App\Services\Inventory\StockService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InventoryItemController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'low_stock' => ['sometimes', 'boolean'],
            'category' => ['sometimes', 'nullable', 'string', 'max:80'],
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'is_active' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = InventoryItem::query()->orderBy('name');

        if (array_key_exists('is_active', $filters)) {
            $query->where('is_active', (bool) $filters['is_active']);
        }

        if (! empty($filters['category'])) {
            $query->where('category', $filters['category']);
        }

        if (! empty($filters['search'])) {
            $term = '%'.$filters['search'].'%';
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', $term)->orWhere('sku', 'like', $term);
            });
        }

        if (! empty($filters['low_stock'])) {
            $query->whereColumn('current_quantity', '<=', 'reorder_level');
        }

        $page = $query->paginate($filters['per_page'] ?? 50);

        return response()->json([
            'items' => collect($page->items())->map(fn (InventoryItem $item) => $this->payload($item))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function store(StoreInventoryItemRequest $request, StockService $stock): JsonResponse
    {
        $data = $request->validated();
        $opening = (float) ($data['opening_quantity'] ?? 0);
        unset($data['opening_quantity']);

        $item = InventoryItem::query()->create([
            ...$data,
            'tenant_id' => TenantContext::id(),
            'current_quantity' => 0,
            'reorder_level' => $data['reorder_level'] ?? 0,
            'cost_per_unit' => $data['cost_per_unit'] ?? 0,
            'is_active' => $data['is_active'] ?? true,
        ]);

        if ($opening > 0) {
            $stock->adjust($item, $opening, StockMovementType::Opening, [
                'user_id' => $request->user()?->id,
                'unit_cost' => $data['cost_per_unit'] ?? null,
                'note' => 'Opening balance',
            ]);
            $item->refresh();
        }

        return response()->json(['item' => $this->payload($item)], 201);
    }

    public function show(InventoryItem $inventoryItem): JsonResponse
    {
        return response()->json(['item' => $this->payload($inventoryItem)]);
    }

    public function update(UpdateInventoryItemRequest $request, InventoryItem $inventoryItem): JsonResponse
    {
        $inventoryItem->fill($request->validated())->save();

        return response()->json(['item' => $this->payload($inventoryItem->fresh() ?? $inventoryItem)]);
    }

    public function destroy(InventoryItem $inventoryItem): JsonResponse
    {
        $inventoryItem->delete();

        return response()->json(['ok' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(InventoryItem $item): array
    {
        return [
            'id' => $item->id,
            'name' => $item->name,
            'sku' => $item->sku,
            'unit' => $item->unit instanceof \BackedEnum ? $item->unit->value : $item->unit,
            'category' => $item->category,
            'current_quantity' => (float) $item->current_quantity,
            'reorder_level' => (float) $item->reorder_level,
            'cost_per_unit' => (float) $item->cost_per_unit,
            'is_active' => (bool) $item->is_active,
            'is_low_stock' => $item->isLowStock(),
            'is_out_of_stock' => $item->isOutOfStock(),
            'created_at' => $item->created_at,
            'updated_at' => $item->updated_at,
        ];
    }
}
