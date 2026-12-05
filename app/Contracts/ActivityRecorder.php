<?php

namespace App\Contracts;

use Illuminate\Database\Eloquent\Model;

interface ActivityRecorder
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function record(string $action, ?Model $subject = null, array $meta = []): void;
}
