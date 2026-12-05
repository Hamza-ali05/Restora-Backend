<?php

namespace App\Listeners;

use App\Events\SessionEstimateChanged;
use App\Events\TableOccupancyChanged;
use App\Models\Tenant;
use App\Services\SeatingEngine;
use App\Support\TenantContext;

class ReassignQueueOnSeatingChange
{
    public function __construct(
        protected SeatingEngine $engine,
    ) {}

    public function handle(TableOccupancyChanged|SessionEstimateChanged $event): void
    {
        $tenantId = $event instanceof TableOccupancyChanged
            ? $event->table->tenant_id
            : $event->session->tenant_id;

        $tenant = Tenant::query()->find($tenantId);
        if (! $tenant) {
            return;
        }

        TenantContext::run($tenant, function () {
            $this->engine->reassign();
        });
    }
}
