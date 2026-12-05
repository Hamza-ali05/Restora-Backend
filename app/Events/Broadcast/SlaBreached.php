<?php

namespace App\Events\Broadcast;

use App\Events\Broadcast\Concerns\BroadcastsAfterCommit;
use App\Support\TenantChannels;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class SlaBreached implements ShouldBroadcastNow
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
            TenantChannels::role($tenantId, 'manager'),
            TenantChannels::role($tenantId, 'admin'),
            TenantChannels::role($tenantId, 'super_admin'),
        ];
    }

    public function broadcastAs(): string
    {
        return 'order.sla_breached';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
