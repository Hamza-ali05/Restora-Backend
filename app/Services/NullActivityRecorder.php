<?php

namespace App\Services;

use App\Contracts\ActivityRecorder;
use Illuminate\Database\Eloquent\Model;

/**
 * No-op activity recorder. Replaced by a persistent implementation in prompt 21.
 */
class NullActivityRecorder implements ActivityRecorder
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function record(string $action, ?Model $subject = null, array $meta = []): void
    {
        //
    }
}
