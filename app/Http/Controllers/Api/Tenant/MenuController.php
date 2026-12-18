<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Contracts\ActivityRecorder;
use App\Http\Controllers\Controller;
use App\Models\MenuAddon;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use App\Support\InputRules;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MenuController extends Controller
{
    public function __construct(
        protected ActivityRecorder $activity,
    ) {}

    public function index(): JsonResponse
    {
        $categories = MenuCategory::query()
            ->with([
                'items' => fn ($q) => $q
                    ->with(['addons' => fn ($aq) => $aq->orderBy('sort_order')->orderBy('name')])
                    ->orderByDesc('is_starred')
                    ->orderBy('sort_order'),
            ])
            ->orderBy('sort_order')
            ->get()
            ->map(fn (MenuCategory $category) => [
                'id' => $category->id,
                'name' => $category->name,
                'sort_order' => $category->sort_order,
                'is_active' => $category->is_active,
                'items' => $category->items->map(fn (MenuItem $item) => $this->itemPayload($item))->values()->all(),
            ]);

        $addons = MenuAddon::query()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(fn (MenuAddon $addon) => [
                'id' => $addon->id,
                'name' => $addon->name,
                'price' => (float) $addon->price,
                'currency' => $addon->currency,
                'image' => $addon->imageUrl(),
                'is_available' => (bool) $addon->is_available,
                'sort_order' => $addon->sort_order,
            ]);

        $deals = MenuDeal::query()
            ->with(['items' => fn ($q) => $q->orderBy('name')])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(fn (MenuDeal $deal) => [
                'id' => $deal->id,
                'name' => $deal->name,
                'description' => $deal->description,
                'price' => (float) $deal->price,
                'currency' => $deal->currency,
                'image' => $deal->imageUrl(),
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
            ]);

        return response()->json([
            'categories' => $categories,
            'addons' => $addons,
            'deals' => $deals,
        ]);
    }

    /**
     * Paginated, server-side item search: name, category name or exact price; optional category / starred filters.
     */
    public function items(Request $request): JsonResponse
    {
        $request->validate([
            'q' => ['nullable', 'string', 'max:160'],
            'category_id' => ['nullable', 'uuid'],
            'starred' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = MenuItem::query()
            ->with(['category:id,name', 'addons' => fn ($q) => $q->orderBy('sort_order')->orderBy('name')])
            ->orderByDesc('is_starred')
            ->orderBy('sort_order')
            ->orderBy('name');

        if ($request->filled('category_id')) {
            $query->where('menu_category_id', $request->string('category_id')->toString());
        }
        if ($request->boolean('starred')) {
            $query->where('is_starred', true);
        }
        if ($request->filled('q')) {
            $raw = trim($request->string('q')->toString());
            $term = InputRules::likeTerm($raw);
            $query->where(function ($q) use ($raw, $term) {
                $q->whereLike('name', $term)
                    ->orWhereHas('category', fn ($c) => $c->whereLike('name', $term));
                if (is_numeric($raw)) {
                    $q->orWhere('price', (float) $raw);
                }
            });
        }

        $page = $query->paginate($request->integer('per_page', 10));

        return response()->json([
            'items' => collect($page->items())->map(fn (MenuItem $item) => [
                ...$this->itemPayload($item),
                'category_name' => $item->category?->name ?? '—',
            ])->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
            ],
        ]);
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

        $this->activity->record('menu.category_created', $category, [
            'name' => $category->name,
            'sort_order' => $category->sort_order,
            'is_active' => $category->is_active,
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

        $before = $menuCategory->only(['name', 'sort_order', 'is_active']);
        $menuCategory->fill($data)->save();

        $this->activity->record('menu.category_updated', $menuCategory, [
            'before' => $before,
            'after' => $menuCategory->only(['name', 'sort_order', 'is_active']),
        ]);

        return response()->json(['category' => $menuCategory]);
    }

    public function destroyCategory(MenuCategory $menuCategory): JsonResponse
    {
        $snapshot = $menuCategory->only(['id', 'name', 'sort_order', 'is_active']);

        DB::transaction(function () use ($menuCategory) {
            $menuCategory->items()->delete();
            $menuCategory->delete();
        });

        $this->activity->record('menu.category_deleted', null, [
            'subject_type' => MenuCategory::class,
            'subject_id' => $snapshot['id'],
            'subject_label' => $snapshot['name'] ?? null,
            'properties' => ['deleted' => $snapshot],
        ]);

        return response()->json(['ok' => true]);
    }

    public function storeItem(Request $request): JsonResponse
    {
        $data = $request->validate([
            'menu_category_id' => ['required', 'uuid', Rule::exists('menu_categories', 'id')->where('tenant_id', TenantContext::id())],
            'name' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:1000'],
            'price' => ['required', 'numeric', 'min:0'],
            'discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'prep_minutes' => ['nullable', 'integer', 'min:1', 'max:180'],
            'is_available' => ['sometimes', 'boolean'],
            'is_specialty' => ['sometimes', 'boolean'],
            'is_starred' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'image' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:2048'],
            'addon_ids' => ['nullable', 'array'],
            'addon_ids.*' => ['uuid', Rule::exists('menu_addons', 'id')->where('tenant_id', TenantContext::id())],
        ]);

        $isStarred = $this->toBool($data['is_starred'] ?? false);
        if ($isStarred) {
            $this->assertCanStar();
        }

        $imagePath = null;
        if ($request->hasFile('image')) {
            $imagePath = $request->file('image')->store('menu/'.TenantContext::id(), 'public');
        }

        $item = MenuItem::query()->create([
            'tenant_id' => TenantContext::id(),
            'menu_category_id' => $data['menu_category_id'],
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'price' => $data['price'],
            'discount_percent' => $this->normalizeDiscountPercent($data['discount_percent'] ?? null),
            'prep_minutes' => $data['prep_minutes'] ?? 15,
            'is_available' => $data['is_available'] ?? true,
            'is_specialty' => $this->toBool($data['is_specialty'] ?? false),
            'is_starred' => $isStarred,
            'sort_order' => $data['sort_order'] ?? 0,
            'image_path' => $imagePath,
        ]);

        $addonIds = $this->normalizeAddonIds($request);
        $item->addons()->sync($addonIds);
        $item->load(['addons' => fn ($q) => $q->orderBy('sort_order')->orderBy('name')]);

        $this->activity->record('menu.item_created', $item, [
            'name' => $item->name,
            'menu_category_id' => $item->menu_category_id,
            'price' => (float) $item->price,
            'discount_percent' => $item->discount_percent !== null ? (float) $item->discount_percent : null,
            'is_specialty' => (bool) $item->is_specialty,
            'is_starred' => (bool) $item->is_starred,
            'addon_ids' => $addonIds,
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
            'discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'prep_minutes' => ['nullable', 'integer', 'min:1', 'max:180'],
            'is_available' => ['sometimes', 'boolean'],
            'is_specialty' => ['sometimes', 'boolean'],
            'is_starred' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'image' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:2048'],
            'addon_ids' => ['nullable', 'array'],
            'addon_ids.*' => ['uuid', Rule::exists('menu_addons', 'id')->where('tenant_id', TenantContext::id())],
        ]);

        $before = $menuItem->only([
            'name', 'description', 'menu_category_id', 'price', 'discount_percent', 'prep_minutes', 'is_available', 'is_specialty', 'is_starred', 'sort_order', 'image_path',
        ]);
        $before['price'] = (float) $before['price'];
        $before['discount_percent'] = $before['discount_percent'] !== null ? (float) $before['discount_percent'] : null;
        unset($data['image'], $data['addon_ids']);
        if (array_key_exists('discount_percent', $data)) {
            $data['discount_percent'] = $this->normalizeDiscountPercent($data['discount_percent']);
        }
        if (array_key_exists('is_specialty', $data)) {
            $data['is_specialty'] = $this->toBool($data['is_specialty']);
        }
        if (array_key_exists('is_starred', $data)) {
            $data['is_starred'] = $this->toBool($data['is_starred']);
            if ($data['is_starred'] && ! $menuItem->is_starred) {
                $this->assertCanStar($menuItem->id);
            }
        }
        $menuItem->fill($data);

        if ($request->hasFile('image')) {
            if ($menuItem->image_path) {
                Storage::disk('public')->delete($menuItem->image_path);
            }
            $menuItem->image_path = $request->file('image')->store('menu/'.TenantContext::id(), 'public');
        }

        $menuItem->save();

        $addonIds = null;
        if ($request->boolean('sync_addons') || $request->exists('addon_ids')) {
            $addonIds = $this->normalizeAddonIds($request);
            $menuItem->addons()->sync($addonIds);
        }
        $menuItem->load(['addons' => fn ($q) => $q->orderBy('sort_order')->orderBy('name')]);

        $after = $menuItem->only([
            'name', 'description', 'menu_category_id', 'price', 'discount_percent', 'prep_minutes', 'is_available', 'is_specialty', 'is_starred', 'sort_order', 'image_path',
        ]);
        $after['price'] = (float) $after['price'];
        $after['discount_percent'] = $after['discount_percent'] !== null ? (float) $after['discount_percent'] : null;

        $this->activity->record('menu.item_updated', $menuItem, [
            'before' => $before,
            'after' => $after,
            'addon_ids' => $addonIds,
        ]);

        return response()->json(['item' => $this->itemPayload($menuItem)]);
    }

    public function destroyItem(MenuItem $menuItem): JsonResponse
    {
        $snapshot = $menuItem->only(['id', 'name', 'menu_category_id', 'price']);
        $snapshot['price'] = (float) $snapshot['price'];
        $menuItem->delete();

        $this->activity->record('menu.item_deleted', null, [
            'subject_type' => MenuItem::class,
            'subject_id' => $snapshot['id'],
            'subject_label' => $snapshot['name'] ?? null,
            'properties' => ['deleted' => $snapshot],
        ]);

        return response()->json(['ok' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function itemPayload(MenuItem $item): array
    {
        $discount = $item->discount_percent !== null ? (float) $item->discount_percent : null;
        $item->loadMissing(['addons' => fn ($q) => $q->orderBy('sort_order')->orderBy('name')]);

        return [
            'id' => $item->id,
            'menu_category_id' => $item->menu_category_id,
            'name' => $item->name,
            'description' => $item->description,
            'price' => (float) $item->price,
            'discount_percent' => $discount,
            'effective_price' => $item->effectivePrice(),
            'currency' => $item->currency,
            'prep_minutes' => $item->prep_minutes,
            'is_available' => $item->is_available,
            'is_specialty' => (bool) $item->is_specialty,
            'is_starred' => (bool) $item->is_starred,
            'sort_order' => $item->sort_order,
            'image' => $item->imageUrl(),
            'addon_ids' => $item->addons->pluck('id')->values()->all(),
            'addons' => $item->addons->map(fn (MenuAddon $addon) => [
                'id' => $addon->id,
                'name' => $addon->name,
                'price' => (float) $addon->price,
                'currency' => $addon->currency,
                'is_available' => (bool) $addon->is_available,
            ])->values()->all(),
        ];
    }

    protected function normalizeDiscountPercent(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        $discount = round((float) $value, 2);

        return $discount > 0 ? min(100, max(0, $discount)) : null;
    }

    /**
     * @return list<string>
     */
    protected function normalizeAddonIds(Request $request): array
    {
        $raw = $request->input('addon_ids', []);
        if (! is_array($raw)) {
            $raw = $raw ? [$raw] : [];
        }

        $ids = array_values(array_unique(array_filter(
            $raw,
            fn ($id) => is_string($id) && $id !== '' && preg_match('/^[0-9a-fA-F-]{36}$/', $id)
        )));

        if ($ids === []) {
            return [];
        }

        return MenuAddon::query()
            ->whereIn('id', $ids)
            ->pluck('id')
            ->all();
    }

    protected function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    protected function assertCanStar(?string $exceptItemId = null): void
    {
        $query = MenuItem::query()->where('is_starred', true);
        if ($exceptItemId) {
            $query->where('id', '!=', $exceptItemId);
        }

        if ($query->count() >= MenuItem::MAX_STARRED) {
            throw ValidationException::withMessages([
                'is_starred' => ['You can star at most '.MenuItem::MAX_STARRED.' menu items.'],
            ]);
        }
    }
}
