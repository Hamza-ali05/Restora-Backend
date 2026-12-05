<?php

namespace App\Events;

use App\Models\TableSession;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class SessionEstimateChanged
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public TableSession $session,
    ) {}
}
