<?php

namespace App\Support;

use App\Models\MenuAddon;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use App\Models\MenuItemIngredient;
use Illuminate\Support\Facades\Cache;

class PublicMenuCache
{
    public static function key(string $tenantId): string
    {
        return 'menu:'.$tenantId;
    }

    public static function forget(?string $tenantId): void
    {
        if (! $tenantId) {
            return;
        }

        Cache::forget(self::key($tenantId));
    }

    /**
     * @return array<string, mixed>
     */
    public static function remember(string $tenantId, callable $builder): array
    {
        return Cache::remember(self::key($tenantId), now()->addMinutes(10), $builder);
    }

    public static function forgetForModel(MenuCategory|MenuItem|MenuItemIngredient|MenuAddon|MenuDeal $model): void
    {
        self::forget((string) $model->tenant_id);
    }
}
