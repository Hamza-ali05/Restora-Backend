<?php

namespace App\Events\Broadcast;

use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/** Immediate broadcast for preparing/ready transitions. */
class OrderStatusChangedNow extends OrderStatusChanged implements ShouldBroadcastNow {}
