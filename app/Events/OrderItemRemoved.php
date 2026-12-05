<?php

namespace App\Events;

use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class OrderItemRemoved
{
    use Dispatchable, SerializesModels;

    /** @var array<string, mixed> */
    public array $orderItemAttributes;

    public function __construct(
        public Order $order,
        OrderItem $orderItem,
        public int $quantity,
        public bool $wasPreparing,
    ) {
        $this->orderItemAttributes = $orderItem->attributesToArray();
    }
}
