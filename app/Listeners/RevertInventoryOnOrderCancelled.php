<?php

namespace App\Listeners;

use App\Events\OrderCancelled;
use App\Models\Tenant;
use App\Services\Inventory\OrderInventoryService;
use App\Support\TenantContext;

class RevertInventoryOnOrderCancelled
{
    public function __construct(
        protected OrderInventoryService $inventory,
    ) {}

    public function handle(OrderCancelled $event): void
    {
        $tenant = Tenant::query()->find($event->order->tenant_id);
        if (! $tenant) {
            return;
        }

        TenantContext::run($tenant, function () use ($event) {
            $this->inventory->undoOrder(
                $event->order->fresh(['items']) ?? $event->order,
                $event->wasPreparing,
                $event->actor,
            );
        });
    }
}
