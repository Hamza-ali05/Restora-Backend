<?php

namespace App\Events\Broadcast;

use App\Events\Broadcast\Concerns\BroadcastsAfterCommit;
use App\Support\TenantChannels;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ActivityRecorded implements ShouldBroadcast
{
    use BroadcastsAfterCommit, Dispatchable, SerializesModels;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(public array $payload) {}

    public function broadcastOn(): array
    {
        $tenantId = (string) ($this->payload['tenant_id'] ?? '');
        if ($tenantId === '') {
            return [];
        }

        return [TenantChannels::role($tenantId, 'super_admin')];
    }

    public function broadcastAs(): string
    {
        return 'activity.recorded';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'id' => $this->payload['id'] ?? null,
            'action' => $this->payload['action'] ?? null,
            'actor_name' => $this->payload['actor_name'] ?? null,
            'subject_label' => $this->payload['subject_label'] ?? null,
            'severity' => $this->payload['severity'] ?? null,
            'created_at' => $this->payload['created_at'] ?? null,
            'tenant_id' => $this->payload['tenant_id'] ?? null,
        ];
    }
}
