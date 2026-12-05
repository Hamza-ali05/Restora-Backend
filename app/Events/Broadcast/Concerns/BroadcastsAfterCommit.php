<?php

namespace App\Events\Broadcast\Concerns;

trait BroadcastsAfterCommit
{
    public bool $afterCommit = true;
}
