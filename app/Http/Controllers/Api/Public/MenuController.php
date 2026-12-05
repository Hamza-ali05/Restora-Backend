<?php

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Controller;
use App\Models\MenuCategory;
use App\Support\PublicMenuCache;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;

class MenuController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $tenantId = TenantContext::id();
        abort_unless($tenantId, 404);

        $categories = PublicMenuCache::remember($tenantId, function () {
            return MenuCategory::query()
                ->where('is_active', true)
                ->with([
                    'items' => fn ($q) => $q
                        ->where('is_available', true)
                        ->orderByDesc('is_starred')
                        ->orderBy('sort_order'),
                ])
                ->orderBy('sort_order')
                ->get()
                ->map(fn (MenuCategory $category) => [
                    'id' => $category->id,
                    'name' => $category->name,
                    'items' => $category->items->map(fn ($item) => [
                        'id' => $item->id,
                        'name' => $item->name,
                        'description' => $item->description,
                        'price' => (float) $item->price,
                        'discount_percent' => $item->discount_percent !== null
                            ? (float) $item->discount_percent
                            : null,
                        'effective_price' => $item->effectivePrice(),
                        'currency' => $item->currency,
                        'prep_minutes' => $item->prep_minutes,
                        'is_specialty' => (bool) $item->is_specialty,
                        'is_starred' => (bool) $item->is_starred,
                        'image' => $item->imageUrl(),
                    ])->values()->all(),
                ])
                ->values()
                ->all();
        });

        $starred = collect($categories)
            ->flatMap(fn (array $category) => $category['items'])
            ->filter(fn (array $item) => $item['is_starred'])
            ->take(3)
            ->values()
            ->all();

        return response()->json([
            'starred' => $starred,
            'categories' => $categories,
        ]);
    }
}
