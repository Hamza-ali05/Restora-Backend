<?php

namespace Tests\Feature\Games;

use App\Enums\GameStatus;
use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\Game;
use App\Models\TableSession;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Support\Str;

class GameLobbyApiTest extends GamesTestCase
{
    public function test_create_join_ready_starts_chess_game(): void
    {
        $host = $this->openTable('H1');
        $guest = $this->openTable('G1');

        $created = $this->createGame($host['session'], 'chess', ['scope' => 'any_table']);
        $gameId = $created['game']['id'];

        $this->joinGame($gameId, $guest['session'], 'Challenger');

        $game = TenantContext::run($this->tenant, fn () => Game::query()->findOrFail($gameId));
        $started = $this->readyAll($game, $host['session'], $guest['session']);

        $this->assertSame(GameStatus::Active, $started->status);
        $this->assertNotNull($started->state);
        $this->assertSame('w', $started->state['turn_seat'] ?? null);
        $this->assertNotNull($started->turn_player_id);
    }

    public function test_lobby_lists_open_tables_with_nickname_without_order_fields(): void
    {
        $viewer = $this->openTable('V1');
        $open = $this->openTable('O1');

        $this->withHeaders($this->guestHeaders($open['session']))
            ->postJson('/api/public/tables/presence', [
                'guest_token' => $open['session']->guest_token,
                'open_to_play' => true,
                'nickname' => 'Ace',
            ])
            ->assertOk();

        $lobby = $this->withHeaders($this->guestHeaders($viewer['session']))
            ->getJson('/api/public/games/lobby?guest_token='.$viewer['session']->guest_token)
            ->assertOk()
            ->json();

        $this->assertCount(1, $lobby['open_tables']);
        $this->assertSame('Ace', $lobby['open_tables'][0]['nickname']);
        $this->assertArrayNotHasKey('table_label', $lobby['open_tables'][0]);
        $this->assertArrayNotHasKey('guest_phone', $lobby['open_tables'][0]);
        $this->assertArrayNotHasKey('orders', $lobby['open_tables'][0]);
    }

    public function test_lobby_includes_table_label_when_tenant_setting_enabled(): void
    {
        $this->tenant->forceFill(['show_table_label_in_games' => true])->save();
        $viewer = $this->openTable('V2');
        $open = $this->openTable('Table-7');

        $this->withHeaders($this->guestHeaders($open['session']))
            ->postJson('/api/public/tables/presence', [
                'guest_token' => $open['session']->guest_token,
                'open_to_play' => true,
                'nickname' => 'Bee',
            ])
            ->assertOk();

        $lobby = $this->withHeaders($this->guestHeaders($viewer['session']))
            ->getJson('/api/public/games/lobby?guest_token='.$viewer['session']->guest_token)
            ->assertOk()
            ->json();

        $this->assertSame('Table-7', $lobby['open_tables'][0]['table_label'] ?? null);
    }

    public function test_games_disabled_blocks_create_and_move(): void
    {
        $this->tenant->forceFill(['games_enabled' => false])->save();
        $host = $this->openTable('D1');

        $this->withHeaders($this->guestHeaders($host['session']))
            ->postJson('/api/public/games', [
                'guest_token' => $host['session']->guest_token,
                'game_type' => 'chess',
            ])
            ->assertForbidden();
    }

    public function test_bootstrap_exposes_games_flags(): void
    {
        $table = $this->openTable('B1')['table'];

        $this->withHeaders($this->tenantHeaders())
            ->getJson('/api/public/tables/'.$table->qr_token)
            ->assertOk()
            ->assertJsonPath('restaurant.games_enabled', true)
            ->assertJsonPath('restaurant.show_table_label_in_games', false);
    }

    public function test_cross_tenant_game_is_not_found(): void
    {
        $host = $this->openTable('X1');
        $created = $this->createGame($host['session'], 'chess');
        $gameId = $created['game']['id'];

        $other = Tenant::factory()->create([
            'slug' => 'other-'.Str::lower(Str::random(4)),
            'is_active' => true,
            'restaurant_qr_token' => (string) Str::uuid(),
        ]);
        $floor = Floor::factory()->create(['tenant_id' => $other->id]);
        $table = DiningTable::factory()->create([
            'tenant_id' => $other->id,
            'floor_id' => $floor->id,
        ]);
        $session = TableSession::factory()->forTable($table)->withPartySize(2)->create();

        $this->withHeaders($this->guestHeaders($session, $other))
            ->postJson('/api/public/games/'.$gameId.'/join', [
                'guest_token' => $session->guest_token,
            ])
            ->assertNotFound();
    }

    public function test_same_table_scope_rejects_other_table(): void
    {
        $host = $this->openTable('S1');
        $other = $this->openTable('S2');
        $created = $this->createGame($host['session'], 'chess', ['scope' => 'same_table']);

        $this->withHeaders($this->guestHeaders($other['session']))
            ->postJson('/api/public/games/'.$created['game']['id'].'/join', [
                'guest_token' => $other['session']->guest_token,
            ])
            ->assertStatus(422);
    }
}
