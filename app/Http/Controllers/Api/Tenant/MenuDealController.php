<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Contracts\ActivityRecorder;
use App\Http\Controllers\Controller;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use App\Support\PublicMenuCache;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MenuDealController extends Controller
{
    public function __construct(
        protected ActivityRecorder $activity,
    ) {}

    public function index(): JsonResponse
    {
        $deals = MenuDeal::query()
            ->with(['items' => fn ($q) => $q->orderBy('name')])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(fn (MenuDeal $deal) => $this->payload($deal));

        return response()->json(['deals' => $deals]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:2000'],
            'price' => ['required', 'numeric', 'min:0'],
            'is_available' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'item_ids' => ['required', 'array', 'min:2'],
            'item_ids.*' => ['uuid', Rule::exists('menu_items', 'id')->where('tenant_id', TenantContext::id())],
        ]);

        $itemIds = array_values(array_unique($data['item_ids']));

        $deal = MenuDeal::query()->create([
            'tenant_id' => TenantContext::id(),
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'price' => $data['price'],
            'is_available' => $data['is_available'] ?? true,
            'sort_order' => $data['sort_order'] ?? 0,
        ]);

        $deal->items()->sync($itemIds);
        $deal->load(['items' => fn ($q) => $q->orderBy('name')]);

        $this->activity->record('menu.deal_created', $deal, [
            'name' => $deal->name,
            'price' => (float) $deal->price,
            'item_ids' => $itemIds,
        ]);
        PublicMenuCache::forgetForModel($deal);

        return response()->json(['deal' => $this->payload($deal)], 201);
    }

    public function update(Request $request, MenuDeal $menuDeal): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:2000'],
            'price' => ['sometimes', 'required', 'numeric', 'min:0'],
            'is_available' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'item_ids' => ['sometimes', 'required', 'array', 'min:2'],
            'item_ids.*' => ['uuid', Rule::exists('menu_items', 'id')->where('tenant_id', TenantContext::id())],
        ]);

        $before = $menuDeal->only(['name', 'description', 'price', 'is_available', 'sort_order']);
        $before['price'] = (float) $before['price'];
        $before['item_ids'] = $menuDeal->items()->pluck('menu_items.id')->all();

        $itemIds = null;
        if (array_key_exists('item_ids', $data)) {
            $itemIds = array_values(array_unique($data['item_ids']));
            unset($data['item_ids']);
        }

        $menuDeal->fill($data)->save();
        if ($itemIds !== null) {
            $menuDeal->items()->sync($itemIds);
        }
        $menuDeal->load(['items' => fn ($q) => $q->orderBy('name')]);

        $this->activity->record('menu.deal_updated', $menuDeal, [
            'before' => $before,
            'after' => [
                'name' => $menuDeal->name,
                'description' => $menuDeal->description,
                'price' => (float) $menuDeal->price,
                'is_available' => (bool) $menuDeal->is_available,
                'sort_order' => $menuDeal->sort_order,
                'item_ids' => $menuDeal->items->pluck('id')->values()->all(),
            ],
        ]);
        PublicMenuCache::forgetForModel($menuDeal);

        return response()->json(['deal' => $this->payload($menuDeal)]);
    }

    public function destroy(MenuDeal $menuDeal): JsonResponse
    {
        $snapshot = [
            'id' => $menuDeal->id,
            'name' => $menuDeal->name,
            'price' => (float) $menuDeal->price,
        ];
        $tenantId = (string) $menuDeal->tenant_id;
        $menuDeal->delete();

        $this->activity->record('menu.deal_deleted', null, [
            'subject_type' => MenuDeal::class,
            'subject_id' => $snapshot['id'],
            'subject_label' => $snapshot['name'],
            'properties' => ['deleted' => $snapshot],
        ]);
        PublicMenuCache::forget($tenantId);

        return response()->json(['ok' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(MenuDeal $deal): array
    {
        $deal->loadMissing(['items' => fn ($q) => $q->orderBy('name')]);

        return [
            'id' => $deal->id,
            'name' => $deal->name,
            'description' => $deal->description,
            'price' => (float) $deal->price,
            'currency' => $deal->currency,
            'is_available' => (bool) $deal->is_available,
            'sort_order' => $deal->sort_order,
            'item_ids' => $deal->items->pluck('id')->values()->all(),
            'items' => $deal->items->map(fn (MenuItem $item) => [
                'id' => $item->id,
                'name' => $item->name,
                'price' => (float) $item->price,
                'currency' => $item->currency,
                'is_available' => (bool) $item->is_available,
            ])->values()->all(),
        ];
    }
}
