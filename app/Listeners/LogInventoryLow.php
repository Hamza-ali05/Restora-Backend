<?php

namespace App\Listeners;

use App\Enums\NotificationSeverity;
use App\Enums\NotificationType;
use App\Enums\UserRole;
use App\Events\InventoryLow;
use App\Services\BroadcastDispatcher;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Log;

class LogInventoryLow
{
    public function __construct(
        protected NotificationService $notifications,
        protected BroadcastDispatcher $broadcasts,
    ) {}

    public function handle(InventoryLow $event): void
    {
        Log::info('inventory.low', [
            'inventory_item_id' => $event->item->id,
            'tenant_id' => $event->item->tenant_id,
            'sku' => $event->item->sku,
            'name' => $event->item->name,
            'quantity_after' => $event->quantityAfter,
            'reorder_level' => $event->reorderLevel,
        ]);

        $this->notifications->notifyRole(
            $event->item->tenant_id,
            [UserRole::Manager, UserRole::Admin, UserRole::SuperAdmin],
            NotificationType::LowStock,
            'Low stock',
            $event->item->name.' is below reorder level ('.$event->quantityAfter.').',
            NotificationSeverity::Warning,
            [
                'inventory_item_id' => $event->item->id,
                'sku' => $event->item->sku,
                'quantity_after' => $event->quantityAfter,
                'reorder_level' => $event->reorderLevel,
            ],
            'low_stock:'.$event->item->id.':'.(string) $event->quantityAfter,
        );

        $this->broadcasts->inventoryLow($event->item, $event->quantityAfter, $event->reorderLevel);
    }
}
