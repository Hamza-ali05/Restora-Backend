<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Enums\StockMovementType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\InventoryStockActionRequest;
use App\Models\InventoryItem;
use App\Models\StockMovement;
use App\Services\Inventory\StockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class InventoryStockController extends Controller
{
    public function purchase(InventoryStockActionRequest $request, InventoryItem $inventoryItem, StockService $stock): JsonResponse
    {
        $data = $request->validated();
        $movement = $stock->purchase($inventoryItem, $data['quantity'], [
            'user_id' => $request->user()?->id,
            'note' => $data['note'] ?? null,
            'unit_cost' => $data['unit_cost'] ?? null,
            'idempotency_key' => $data['idempotency_key'] ?? null,
        ]);

        return response()->json([
            'movement' => $this->movementPayload($movement),
            'item' => [
                'id' => $inventoryItem->fresh()?->id,
                'current_quantity' => (float) $inventoryItem->fresh()?->current_quantity,
            ],
        ]);
    }

    public function adjust(InventoryStockActionRequest $request, InventoryItem $inventoryItem, StockService $stock): JsonResponse
    {
        $data = $request->validated();
        $movement = $stock->manualAdjust($inventoryItem, $data['quantity'], [
            'user_id' => $request->user()?->id,
            'note' => $data['note'] ?? null,
            'idempotency_key' => $data['idempotency_key'] ?? null,
        ]);

        return response()->json([
            'movement' => $this->movementPayload($movement),
            'item' => [
                'id' => $inventoryItem->fresh()?->id,
                'current_quantity' => (float) $inventoryItem->fresh()?->current_quantity,
            ],
        ]);
    }

    public function waste(InventoryStockActionRequest $request, InventoryItem $inventoryItem, StockService $stock): JsonResponse
    {
        $data = $request->validated();
        $movement = $stock->waste($inventoryItem, $data['quantity'], [
            'user_id' => $request->user()?->id,
            'note' => $data['note'] ?? null,
            'idempotency_key' => $data['idempotency_key'] ?? null,
        ]);

        return response()->json([
            'movement' => $this->movementPayload($movement),
            'item' => [
                'id' => $inventoryItem->fresh()?->id,
                'current_quantity' => (float) $inventoryItem->fresh()?->current_quantity,
            ],
        ]);
    }

    public function movements(Request $request, InventoryItem $inventoryItem): JsonResponse
    {
        $filters = $request->validate([
            'type' => ['sometimes', Rule::in(StockMovementType::values())],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = StockMovement::query()
            ->where('inventory_item_id', $inventoryItem->id)
            ->orderByDesc('created_at');

        if (! empty($filters['type'])) {
            $query->where('type', $filters['type']);
        }

        if (! empty($filters['from'])) {
            $query->where('created_at', '>=', $filters['from']);
        }

        if (! empty($filters['to'])) {
            $query->where('created_at', '<=', $filters['to']);
        }

        $page = $query->paginate($filters['per_page'] ?? 50);

        return response()->json([
            'movements' => collect($page->items())->map(fn (StockMovement $m) => $this->movementPayload($m))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function movementPayload(StockMovement $movement): array
    {
        return [
            'id' => $movement->id,
            'inventory_item_id' => $movement->inventory_item_id,
            'type' => $movement->type instanceof \BackedEnum ? $movement->type->value : $movement->type,
            'quantity_delta' => (float) $movement->quantity_delta,
            'quantity_after' => (float) $movement->quantity_after,
            'unit_cost' => $movement->unit_cost !== null ? (float) $movement->unit_cost : null,
            'order_id' => $movement->order_id,
            'order_item_id' => $movement->order_item_id,
            'user_id' => $movement->user_id,
            'note' => $movement->note,
            'idempotency_key' => $movement->idempotency_key,
            'created_at' => $movement->created_at,
        ];
    }
}
