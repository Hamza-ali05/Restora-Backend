<?php

namespace App\Listeners;

use App\Events\OrderItemRemoved;
use App\Models\Tenant;
use App\Services\Inventory\OrderInventoryService;
use App\Support\TenantContext;

class RevertInventoryOnOrderItemRemoved
{
    public function __construct(
        protected OrderInventoryService $inventory,
    ) {}

    public function handle(OrderItemRemoved $event): void
    {
        $tenant = Tenant::query()->find($event->order->tenant_id);
        if (! $tenant) {
            return;
        }

        TenantContext::run($tenant, function () use ($event) {
            $this->inventory->undoOrderItem(
                $event->order,
                $event->orderItemAttributes,
                $event->quantity,
                $event->wasPreparing,
            );
        });
    }
}
