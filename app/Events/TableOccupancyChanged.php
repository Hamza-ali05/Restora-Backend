<?php

namespace App\Events;

use App\Models\DiningTable;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TableOccupancyChanged
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public DiningTable $table,
    ) {}
}
