<?php

namespace App\Events;

use App\Models\InventoryItem;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class InventoryLow
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public InventoryItem $item,
        public float $quantityAfter,
        public float $reorderLevel,
    ) {}
}
