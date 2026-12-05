<?php

namespace App\Support;

use App\Models\Tenant;

final class TaxRate
{
    public static function for(?Tenant $tenant): float
    {
        if ($tenant !== null && $tenant->tax_rate_percent !== null) {
            return (float) $tenant->tax_rate_percent;
        }

        return (float) config('restora.orders.tax_rate_percent', 5);
    }

    public static function fraction(?Tenant $tenant): float
    {
        return self::for($tenant) / 100;
    }
}
