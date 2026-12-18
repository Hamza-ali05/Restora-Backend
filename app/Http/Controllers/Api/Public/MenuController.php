<?php

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Controller;
use App\Models\MenuAddon;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\TenantPaymentMethod;
use App\Support\PublicMenuCache;
use App\Support\TaxRate;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;

class MenuController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $tenantId = TenantContext::id();
        abort_unless($tenantId, 404);

        $payload = PublicMenuCache::remember($tenantId, function () {
            $categories = MenuCategory::query()
                ->where('is_active', true)
                ->with([
                    'items' => fn ($q) => $q
                        ->where('is_available', true)
                        ->with(['addons' => fn ($aq) => $aq
                            ->where('is_available', true)
                            ->orderBy('sort_order')
                            ->orderBy('name')])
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
                        'addons' => $item->addons->map(fn ($addon) => [
                            'id' => $addon->id,
                            'name' => $addon->name,
                            'price' => (float) $addon->price,
                            'currency' => $addon->currency,
                            'image' => $addon->imageUrl(),
                        ])->values()->all(),
                    ])->values()->all(),
                ])
                ->values()
                ->all();

            $deals = MenuDeal::query()
                ->where('is_available', true)
                ->with(['items' => fn ($q) => $q->where('is_available', true)->orderBy('name')])
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get()
                ->filter(fn (MenuDeal $deal) => $deal->items->count() >= 2)
                ->map(fn (MenuDeal $deal) => [
                    'id' => $deal->id,
                    'name' => $deal->name,
                    'description' => $deal->description,
                    'price' => (float) $deal->price,
                    'currency' => $deal->currency,
                    'image' => $deal->imageUrl(),
                    'items' => $deal->items->map(fn ($item) => [
                        'id' => $item->id,
                        'name' => $item->name,
                        'price' => (float) $item->price,
                        'currency' => $item->currency,
                        'image' => $item->imageUrl(),
                    ])->values()->all(),
                ])
                ->values()
                ->all();

            $addons = MenuAddon::query()
                ->where('is_available', true)
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get()
                ->map(fn (MenuAddon $addon) => [
                    'id' => $addon->id,
                    'name' => $addon->name,
                    'price' => (float) $addon->price,
                    'currency' => $addon->currency,
                    'image' => $addon->imageUrl(),
                ])
                ->values()
                ->all();

            return [
                'categories' => $categories,
                'deals' => $deals,
                'addons' => $addons,
            ];
        });

        $starred = collect($payload['categories'])
            ->flatMap(fn (array $category) => $category['items'])
            ->filter(fn (array $item) => $item['is_starred'])
            ->take(3)
            ->values()
            ->all();

        TenantPaymentMethod::seedDefaultsFor($tenantId);
        $paymentMethods = TenantPaymentMethod::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('label')
            ->get()
            ->map(fn (TenantPaymentMethod $row) => [
                'method' => $row->method,
                'tax_rate_percent' => (float) $row->tax_rate_percent,
                'label' => $row->label,
                'icon' => $row->icon,
            ])
            ->values()
            ->all();

        return response()->json([
            'starred' => $starred,
            'categories' => $payload['categories'],
            'deals' => $payload['deals'] ?? [],
            'addons' => $payload['addons'] ?? [],
            'payment_methods' => $paymentMethods,
            'tax_rate_percent' => TaxRate::for(TenantContext::tenant()),
        ]);
    }
}
