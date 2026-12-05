<?php

namespace App\Support;

use App\Models\Tenant;

final class KitchenSla
{
    public static function minutes(?Tenant $tenant): int
    {
        if ($tenant !== null && $tenant->kitchen_sla_minutes !== null) {
            return max(1, (int) $tenant->kitchen_sla_minutes);
        }

        return max(1, (int) config('restora.orders.kitchen_sla_minutes', 10));
    }

    public static function escalationMinutes(): int
    {
        return max(1, (int) config('restora.orders.kitchen_sla_escalation_minutes', 5));
    }
}
