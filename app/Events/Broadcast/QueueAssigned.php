<?php

namespace App\Events\Broadcast;

use App\Events\Broadcast\Concerns\BroadcastsAfterCommit;
use App\Support\TenantChannels;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class QueueAssigned implements ShouldBroadcast
{
    use BroadcastsAfterCommit, Dispatchable, SerializesModels;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(public array $payload) {}

    public function broadcastOn(): array
    {
        $tenantId = (string) $this->payload['tenant_id'];
        $channels = [TenantChannels::floor($tenantId)];

        if (! empty($this->payload['queue_token'])) {
            $channels[] = TenantChannels::guestQueue((string) $this->payload['queue_token']);
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'queue.assigned';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
