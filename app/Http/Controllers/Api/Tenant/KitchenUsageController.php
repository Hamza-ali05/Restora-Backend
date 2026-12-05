<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\StockMovement;
use App\Services\Inventory\OrderInventoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class KitchenUsageController extends Controller
{
    public function suggestions(Order $order, OrderInventoryService $inventory): JsonResponse
    {
        return response()->json([
            'order_id' => $order->id,
            'suggestions' => $inventory->usageSuggestions($order),
        ]);
    }

    public function store(Request $request, Order $order, OrderInventoryService $inventory): JsonResponse
    {
        $data = $request->validate([
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.inventory_item_id' => ['required', 'uuid'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
            'lines.*.note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'idempotency_key' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);

        $result = $inventory->logManualUsage(
            $order,
            $data['lines'],
            $request->user(),
            $data['idempotency_key'] ?? null,
        );

        return response()->json([
            'order_id' => $order->id,
            'additional' => $result['additional'],
            'movements' => collect($result['movements'])->map(fn (StockMovement $m) => [
                'id' => $m->id,
                'inventory_item_id' => $m->inventory_item_id,
                'type' => $m->type instanceof \BackedEnum ? $m->type->value : $m->type,
                'quantity_delta' => (float) $m->quantity_delta,
                'quantity_after' => (float) $m->quantity_after,
                'note' => $m->note,
                'created_at' => $m->created_at,
            ])->values(),
        ]);
    }
}
