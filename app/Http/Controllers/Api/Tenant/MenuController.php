<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class MenuController extends Controller
{
    public function index(): JsonResponse
    {
        $categories = MenuCategory::query()
            ->with(['items' => fn ($q) => $q->orderBy('sort_order')])
            ->orderBy('sort_order')
            ->get()
            ->map(fn (MenuCategory $category) => [
                'id' => $category->id,
                'name' => $category->name,
                'sort_order' => $category->sort_order,
                'is_active' => $category->is_active,
                'items' => $category->items->map(fn (MenuItem $item) => $this->itemPayload($item))->values()->all(),
            ]);

        return response()->json(['categories' => $categories]);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $category = MenuCategory::query()->create([
            'tenant_id' => TenantContext::id(),
            'name' => $data['name'],
            'sort_order' => $data['sort_order'] ?? 0,
            'is_active' => $data['is_active'] ?? true,
        ]);

        return response()->json(['category' => $category], 201);
    }

    public function updateCategory(Request $request, MenuCategory $menuCategory): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $menuCategory->fill($data)->save();

        return response()->json(['category' => $menuCategory]);
    }

    public function destroyCategory(MenuCategory $menuCategory): JsonResponse
    {
        DB::transaction(function () use ($menuCategory) {
            $menuCategory->items()->delete();
            $menuCategory->delete();
        });

        return response()->json(['ok' => true]);
    }

    public function storeItem(Request $request): JsonResponse
    {
        $data = $request->validate([
            'menu_category_id' => ['required', 'uuid', Rule::exists('menu_categories', 'id')->where('tenant_id', TenantContext::id())],
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:1000'],
            'price' => ['required', 'numeric', 'min:0'],
            'prep_minutes' => ['nullable', 'integer', 'min:1', 'max:180'],
            'is_available' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ]);

        $item = MenuItem::query()->create([
            'tenant_id' => TenantContext::id(),
            'menu_category_id' => $data['menu_category_id'],
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'price' => $data['price'],
            'prep_minutes' => $data['prep_minutes'] ?? 15,
            'is_available' => $data['is_available'] ?? true,
            'sort_order' => $data['sort_order'] ?? 0,
        ]);

        return response()->json(['item' => $this->itemPayload($item)], 201);
    }

    public function updateItem(Request $request, MenuItem $menuItem): JsonResponse
    {
        $data = $request->validate([
            'menu_category_id' => ['sometimes', 'required', 'uuid', Rule::exists('menu_categories', 'id')->where('tenant_id', TenantContext::id())],
            'name' => ['sometimes', 'required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:1000'],
            'price' => ['sometimes', 'required', 'numeric', 'min:0'],
            'prep_minutes' => ['nullable', 'integer', 'min:1', 'max:180'],
            'is_available' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ]);

        $menuItem->fill($data)->save();

        return response()->json(['item' => $this->itemPayload($menuItem)]);
    }

    public function destroyItem(MenuItem $menuItem): JsonResponse
    {
        $menuItem->delete();

        return response()->json(['ok' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function itemPayload(MenuItem $item): array
    {
        return [
            'id' => $item->id,
            'menu_category_id' => $item->menu_category_id,
            'name' => $item->name,
            'description' => $item->description,
            'price' => (float) $item->price,
            'currency' => $item->currency,
            'prep_minutes' => $item->prep_minutes,
            'is_available' => $item->is_available,
            'sort_order' => $item->sort_order,
            'image' => $item->imageUrl(),
        ];
    }
}
