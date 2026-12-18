<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Contracts\ActivityRecorder;
use App\Http\Controllers\Controller;
use App\Models\MenuAddon;
use App\Support\InputRules;
use App\Support\PublicMenuCache;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class MenuAddonController extends Controller
{
    public function __construct(
        protected ActivityRecorder $activity,
    ) {}

    /**
     * Paginated, server-side searchable addon list (search by name, case-insensitive).
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'q' => ['nullable', 'string', 'max:160'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = MenuAddon::query()->orderBy('sort_order')->orderBy('name');
        if ($request->filled('q')) {
            $query->whereLike('name', InputRules::likeTerm($request->string('q')->toString()));
        }

        $page = $query->paginate($request->integer('per_page', 10));

        return response()->json([
            'addons' => collect($page->items())->map(fn (MenuAddon $row) => $this->payload($row))->values(),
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

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'price' => ['required', 'numeric', 'min:0'],
            'image' => ['nullable', ...InputRules::image()],
            'is_available' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ]);

        $addon = MenuAddon::query()->create([
            'tenant_id' => TenantContext::id(),
            'name' => $data['name'],
            'price' => $data['price'],
            'image_path' => $request->file('image')?->store('menu-addons', 'public'),
            'is_available' => $data['is_available'] ?? true,
            'sort_order' => $data['sort_order'] ?? 0,
        ]);

        $this->activity->record('menu.addon_created', $addon, [
            'name' => $addon->name,
            'price' => (float) $addon->price,
        ]);
        PublicMenuCache::forgetForModel($addon);

        return response()->json(['addon' => $this->payload($addon)], 201);
    }

    public function update(Request $request, MenuAddon $menuAddon): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:160'],
            'price' => ['sometimes', 'required', 'numeric', 'min:0'],
            'image' => ['nullable', ...InputRules::image()],
            'is_available' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ]);

        $before = $menuAddon->only(['name', 'price', 'is_available', 'sort_order']);
        $before['price'] = (float) $before['price'];
        unset($data['image']);
        if ($request->hasFile('image')) {
            if ($menuAddon->image_path) {
                Storage::disk('public')->delete($menuAddon->image_path);
            }
            $data['image_path'] = $request->file('image')->store('menu-addons', 'public');
        }
        $menuAddon->fill($data)->save();

        $this->activity->record('menu.addon_updated', $menuAddon, [
            'before' => $before,
            'after' => [
                'name' => $menuAddon->name,
                'price' => (float) $menuAddon->price,
                'is_available' => (bool) $menuAddon->is_available,
                'sort_order' => $menuAddon->sort_order,
            ],
        ]);
        PublicMenuCache::forgetForModel($menuAddon);

        return response()->json(['addon' => $this->payload($menuAddon)]);
    }

    public function destroy(MenuAddon $menuAddon): JsonResponse
    {
        $snapshot = [
            'id' => $menuAddon->id,
            'name' => $menuAddon->name,
            'price' => (float) $menuAddon->price,
        ];
        $tenantId = (string) $menuAddon->tenant_id;
        if ($menuAddon->image_path) {
            Storage::disk('public')->delete($menuAddon->image_path);
        }
        $menuAddon->delete();

        $this->activity->record('menu.addon_deleted', null, [
            'subject_type' => MenuAddon::class,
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
    protected function payload(MenuAddon $addon): array
    {
        return [
            'id' => $addon->id,
            'name' => $addon->name,
            'price' => (float) $addon->price,
            'currency' => $addon->currency,
            'image' => $addon->imageUrl(),
            'is_available' => (bool) $addon->is_available,
            'sort_order' => $addon->sort_order,
        ];
    }
}
