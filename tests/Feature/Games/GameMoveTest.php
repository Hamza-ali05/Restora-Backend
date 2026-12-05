<?php

namespace Tests\Feature\Games;

use App\Enums\GameStatus;
use App\Events\Broadcast\GameStateChanged;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\TableSession;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Event;

class GameMoveTest extends GamesTestCase
{
    /**
     * @return array{game: Game, white: TableSession, black: TableSession, whitePlayer: GamePlayer, blackPlayer: GamePlayer}
     */
    protected function startChess(): array
    {
        $host = $this->openTable('C1');
        $guest = $this->openTable('C2');
        $created = $this->createGame($host['session'], 'chess');
        $this->joinGame($created['game']['id'], $guest['session']);
        $game = TenantContext::run($this->tenant, fn () => Game::query()->findOrFail($created['game']['id']));
        $game = $this->readyAll($game, $host['session'], $guest['session']);

        $white = $game->players->firstWhere('seat', 'w');
        $black = $game->players->firstWhere('seat', 'b');

        return [
            'game' => $game,
            'white' => $host['session'],
            'black' => $guest['session'],
            'whitePlayer' => $white,
            'blackPlayer' => $black,
        ];
    }

    public function test_legal_chess_move_and_illegal_rejected(): void
    {
        Event::fake([GameStateChanged::class]);
        $ctx = $this->startChess();

        $ok = $this->withHeaders($this->guestHeaders($ctx['white']))
            ->postJson('/api/public/games/'.$ctx['game']->id.'/move', [
                'guest_token' => $ctx['white']->guest_token,
                'expected_version' => 0,
                'move' => ['san' => 'e4'],
            ])
            ->assertOk()
            ->json('game');

        $this->assertSame(1, $ok['version']);
        $this->assertStringContainsString('e4', implode(' ', $ok['state']['moves'] ?? []));

        $this->withHeaders($this->guestHeaders($ctx['black']))
            ->postJson('/api/public/games/'.$ctx['game']->id.'/move', [
                'guest_token' => $ctx['black']->guest_token,
                'expected_version' => 1,
                'move' => ['san' => 'e5'],
            ])
            ->assertOk();

        $this->withHeaders($this->guestHeaders($ctx['white']))
            ->postJson('/api/public/games/'.$ctx['game']->id.'/move', [
                'guest_token' => $ctx['white']->guest_token,
                'expected_version' => 2,
                'move' => ['san' => 'e5'],
            ])
            ->assertStatus(422);
    }

    public function test_out_of_turn_and_non_participant_forbidden(): void
    {
        $ctx = $this->startChess();
        $stranger = $this->openTable('CX');

        $this->withHeaders($this->guestHeaders($ctx['black']))
            ->postJson('/api/public/games/'.$ctx['game']->id.'/move', [
                'guest_token' => $ctx['black']->guest_token,
                'expected_version' => 0,
                'move' => ['san' => 'e5'],
            ])
            ->assertStatus(422);

        $this->withHeaders($this->guestHeaders($stranger['session']))
            ->postJson('/api/public/games/'.$ctx['game']->id.'/move', [
                'guest_token' => $stranger['session']->guest_token,
                'expected_version' => 0,
                'move' => ['san' => 'e4'],
            ])
            ->assertForbidden();
    }

    public function test_stale_version_returns_409(): void
    {
        $ctx = $this->startChess();

        $this->withHeaders($this->guestHeaders($ctx['white']))
            ->postJson('/api/public/games/'.$ctx['game']->id.'/move', [
                'guest_token' => $ctx['white']->guest_token,
                'expected_version' => 0,
                'move' => ['san' => 'e4'],
            ])
            ->assertOk();

        $this->withHeaders($this->guestHeaders($ctx['black']))
            ->postJson('/api/public/games/'.$ctx['game']->id.'/move', [
                'guest_token' => $ctx['black']->guest_token,
                'expected_version' => 0,
                'move' => ['san' => 'e5'],
            ])
            ->assertStatus(409);
    }

    public function test_ludo_ignores_client_dice_and_sets_server_dice(): void
    {
        $host = $this->openTable('L1');
        $guest = $this->openTable('L2');
        $created = $this->createGame($host['session'], 'ludo', ['max_players' => 2]);
        $this->joinGame($created['game']['id'], $guest['session']);
        $game = TenantContext::run($this->tenant, fn () => Game::query()->findOrFail($created['game']['id']));
        $game = $this->readyAll($game, $host['session'], $guest['session']);

        $response = $this->withHeaders($this->guestHeaders($host['session']))
            ->postJson('/api/public/games/'.$game->id.'/move', [
                'guest_token' => $host['session']->guest_token,
                'expected_version' => 0,
                'move' => ['action' => 'roll', 'dice' => 6],
            ])
            ->assertOk()
            ->json('game');

        $dice = $response['state']['dice'] ?? null;
        // After roll: either dice 1-6 still pending move, or null if no moves and turn passed.
        if ($dice !== null) {
            $this->assertIsInt($dice);
            $this->assertGreaterThanOrEqual(1, $dice);
            $this->assertLessThanOrEqual(6, $dice);
            $this->assertFalse($response['state']['pending_roll'] ?? true);
        } else {
            $this->assertTrue($response['state']['pending_roll'] ?? false);
            $this->assertNotSame('0', $response['state']['turn_seat'] ?? '0');
        }
        $this->assertSame(1, $response['version']);
    }

    public function test_snooker_legal_miss_and_illegal_score_rejected(): void
    {
        $host = $this->openTable('N1');
        $guest = $this->openTable('N2');
        $created = $this->createGame($host['session'], 'snooker');
        $this->joinGame($created['game']['id'], $guest['session']);
        $game = TenantContext::run($this->tenant, fn () => Game::query()->findOrFail($created['game']['id']));
        $game = $this->readyAll($game, $host['session'], $guest['session']);

        $state = $game->state;
        $state['scores']['a'] = 0;

        $this->withHeaders($this->guestHeaders($host['session']))
            ->postJson('/api/public/games/'.$game->id.'/move', [
                'guest_token' => $host['session']->guest_token,
                'expected_version' => 0,
                'move' => [
                    'resulting_state' => $state,
                    'claim' => ['potted' => [], 'foul' => false],
                ],
            ])
            ->assertOk();

        $bad = $game->fresh()->state;
        $bad['scores']['a'] = 50;

        $this->withHeaders($this->guestHeaders($guest['session']))
            ->postJson('/api/public/games/'.$game->id.'/move', [
                'guest_token' => $guest['session']->guest_token,
                'expected_version' => 1,
                'move' => [
                    'resulting_state' => $bad,
                    'claim' => ['potted' => ['red'], 'foul' => false],
                ],
            ])
            ->assertStatus(422);
    }

    public function test_games_disabled_blocks_move(): void
    {
        $ctx = $this->startChess();
        $this->tenant->forceFill(['games_enabled' => false])->save();

        $this->withHeaders($this->guestHeaders($ctx['white']))
            ->postJson('/api/public/games/'.$ctx['game']->id.'/move', [
                'guest_token' => $ctx['white']->guest_token,
                'expected_version' => 0,
                'move' => ['san' => 'e4'],
            ])
            ->assertForbidden();

        $this->assertSame(GameStatus::Active, $ctx['game']->fresh()->status);
    }
}
