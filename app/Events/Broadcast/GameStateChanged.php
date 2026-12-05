<?php

namespace App\Events\Broadcast;

use App\Events\Broadcast\Concerns\BroadcastsAfterCommit;
use App\Support\TenantChannels;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class GameStateChanged implements ShouldBroadcast
{
    use BroadcastsAfterCommit, Dispatchable, SerializesModels;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(public array $payload) {}

    public function broadcastOn(): array
    {
        $channels = [];

        if (! empty($this->payload['game_id'])) {
            $channels[] = TenantChannels::guestGame((string) $this->payload['game_id']);
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'game.state_changed';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'game_id' => $this->payload['game_id'] ?? null,
            'version' => $this->payload['version'] ?? null,
            'status' => $this->payload['status'] ?? null,
            'game_type' => $this->payload['game_type'] ?? null,
            'turn_player_id' => $this->payload['turn_player_id'] ?? null,
            'state' => $this->payload['state'] ?? null,
            'tenant_id' => $this->payload['tenant_id'] ?? null,
        ];
    }
}
