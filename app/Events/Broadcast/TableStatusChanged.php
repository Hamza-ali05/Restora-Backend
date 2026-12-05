<?php

namespace App\Events\Broadcast;

use App\Events\Broadcast\Concerns\BroadcastsAfterCommit;
use App\Support\TenantChannels;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TableStatusChanged implements ShouldBroadcast
{
    use BroadcastsAfterCommit, Dispatchable, SerializesModels;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(public array $payload) {}

    public function broadcastOn(): array
    {
        $tenantId = (string) $this->payload['tenant_id'];

        return [
            TenantChannels::floor($tenantId),
        ];
    }

    public function broadcastAs(): string
    {
        return 'table.status_changed';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
