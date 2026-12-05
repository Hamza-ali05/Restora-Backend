<?php

namespace Tests\Feature\Games;

use App\Models\Game;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Broadcast;

class GameChannelAuthTest extends GamesTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
            'broadcasting.connections.reverb.options' => [
                'host' => 'localhost',
                'port' => 8080,
                'scheme' => 'http',
                'useTLS' => false,
            ],
        ]);

        Broadcast::forgetDrivers();
        require base_path('routes/channels.php');
    }

    public function test_participant_can_auth_guest_game_channel(): void
    {
        $host = $this->openTable('CH1');
        $created = $this->createGame($host['session'], 'chess');
        $gameId = $created['game']['id'];

        $this->withHeaders($this->guestHeaders($host['session']))
            ->postJson('/api/public/broadcasting/auth', [
                'channel_name' => 'private-guest.game.'.$gameId,
                'socket_id' => '1234.5678',
            ])
            ->assertOk()
            ->assertJsonStructure(['auth']);
    }

    public function test_stranger_cannot_auth_guest_game_channel(): void
    {
        $host = $this->openTable('CH2');
        $stranger = $this->openTable('CH3');
        $created = $this->createGame($host['session'], 'chess');
        $gameId = $created['game']['id'];

        $this->withHeaders($this->guestHeaders($stranger['session']))
            ->postJson('/api/public/broadcasting/auth', [
                'channel_name' => 'private-guest.game.'.$gameId,
                'socket_id' => '1234.5678',
            ])
            ->assertForbidden();

        TenantContext::run($this->tenant, function () use ($gameId) {
            $this->assertTrue(Game::query()->whereKey($gameId)->exists());
        });
    }
}
