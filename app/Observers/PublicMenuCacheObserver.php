<?php

namespace App\Observers;

use App\Models\MenuAddon;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use App\Models\MenuItemIngredient;
use App\Support\PublicMenuCache;

class PublicMenuCacheObserver
{
    public function saved(MenuCategory|MenuItem|MenuItemIngredient|MenuAddon|MenuDeal $model): void
    {
        PublicMenuCache::forgetForModel($model);
    }

    public function deleted(MenuCategory|MenuItem|MenuItemIngredient|MenuAddon|MenuDeal $model): void
    {
        PublicMenuCache::forgetForModel($model);
    }
}
