<?php

namespace App\Events\Broadcast;

use App\Events\Broadcast\Concerns\BroadcastsAfterCommit;
use App\Support\TenantChannels;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class OrderStatusChanged implements ShouldBroadcast
{
    use BroadcastsAfterCommit, Dispatchable, SerializesModels;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(public array $payload) {}

    public function broadcastOn(): array
    {
        $tenantId = (string) $this->payload['tenant_id'];
        $channels = [
            TenantChannels::floor($tenantId),
            TenantChannels::role($tenantId, 'manager'),
            TenantChannels::role($tenantId, 'admin'),
            TenantChannels::role($tenantId, 'super_admin'),
        ];

        if (! empty($this->payload['table_session_id'])) {
            $channels[] = TenantChannels::guestTable((string) $this->payload['table_session_id']);
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'order.status_changed';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
