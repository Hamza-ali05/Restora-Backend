<?php

namespace App\Services\Games;

use App\Enums\GameInviteStatus;
use App\Enums\GameScope;
use App\Enums\GameStatus;
use App\Enums\GameType;
use App\Models\DiningTable;
use App\Models\Game;
use App\Models\GameInvite;
use App\Models\GamePlayer;
use App\Models\TableSession;
use App\Models\Tenant;
use App\Services\BroadcastDispatcher;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class GameLobbyService
{
    public function __construct(
        protected GameEngineResolver $engines,
        protected BroadcastDispatcher $broadcasts,
    ) {}

    public function assertGamesEnabled(?Tenant $tenant = null): void
    {
        $tenant ??= TenantContext::tenant();
        if (! $tenant || $tenant->games_enabled === false) {
            throw new HttpException(403, 'Games are disabled for this restaurant.');
        }
    }

    /**
     * @return array{games: list<array<string, mixed>>, open_tables: list<array<string, mixed>>}
     */
    public function lobby(TableSession $session): array
    {
        $this->assertGamesEnabled();
        $this->touchPlayerPresence($session);

        $tenant = TenantContext::tenant();
        $showLabel = (bool) ($tenant?->show_table_label_in_games);

        $games = Game::query()
            ->with(['players.tableSession.diningTable'])
            ->whereIn('status', [GameStatus::Lobby, GameStatus::Active])
            ->where(function ($q) use ($session) {
                $q->where('scope', GameScope::AnyTable)
                    ->orWhere(function ($q2) use ($session) {
                        $q2->where('scope', GameScope::SameTable)
                            ->where('host_table_session_id', $session->id);
                    })
                    ->orWhereHas('players', fn ($p) => $p->where('table_session_id', $session->id));
            })
            ->orderByDesc('updated_at')
            ->limit(50)
            ->get()
            ->map(fn (Game $g) => $this->gamePayload($g, includeState: false))
            ->all();

        $openTables = TableSession::query()
            ->with('diningTable')
            ->active()
            ->where('open_to_play', true)
            ->where('id', '!=', $session->id)
            ->whereNotNull('game_nickname')
            ->where('game_presence_at', '>=', now()->subMinutes(15))
            ->orderByDesc('game_presence_at')
            ->limit(40)
            ->get()
            ->map(function (TableSession $s) use ($showLabel) {
                $row = [
                    'table_session_id' => $s->id,
                    'nickname' => $s->game_nickname,
                ];
                if ($showLabel) {
                    $row['table_label'] = $s->diningTable?->label;
                }

                return $row;
            })
            ->all();

        return ['games' => $games, 'open_tables' => $openTables];
    }

    /**
     * @param  array{game_type: string, scope?: string, max_players?: int, nickname?: string}  $data
     */
    public function create(TableSession $session, array $data): Game
    {
        $this->assertGamesEnabled();

        $type = GameType::from($data['game_type']);
        $scope = GameScope::from($data['scope'] ?? GameScope::SameTable->value);
        $max = max(2, min(4, (int) ($data['max_players'] ?? ($type === GameType::Snooker ? 2 : 2))));
        if ($type === GameType::Chess || $type === GameType::Snooker) {
            $max = 2;
        }
        if ($type === GameType::Ludo) {
            $max = max(2, min(4, (int) ($data['max_players'] ?? 4)));
        }

        $nickname = $this->nickname($session, $data['nickname'] ?? null);

        return DB::transaction(function () use ($session, $type, $scope, $max, $nickname) {
            $game = Game::query()->create([
                'tenant_id' => $session->tenant_id,
                'game_type' => $type,
                'status' => GameStatus::Lobby,
                'host_table_session_id' => $session->id,
                'max_players' => $max,
                'scope' => $scope,
                'state' => null,
                'version' => 0,
            ]);

            $this->addPlayer($game, $session, $nickname, seat: $this->seatForIndex($type, 0));

            return $game->fresh(['players.tableSession.diningTable']);
        });
    }

    public function join(Game $game, TableSession $session, ?string $nickname = null): Game
    {
        $this->assertGamesEnabled();
        $game->load('players');

        if ($game->status !== GameStatus::Lobby) {
            throw ValidationException::withMessages(['game' => ['Game is not joinable.']]);
        }
        if ($game->players->count() >= $game->max_players) {
            throw ValidationException::withMessages(['game' => ['Game is full.']]);
        }
        if ($game->scope === GameScope::SameTable && $session->id !== $game->host_table_session_id) {
            throw ValidationException::withMessages(['game' => ['This game is same-table only.']]);
        }
        if ($game->players->contains(fn (GamePlayer $p) => $p->table_session_id === $session->id)) {
            return $game->fresh(['players.tableSession.diningTable']);
        }

        $seat = $this->seatForIndex($game->game_type, $game->players->count());
        $this->addPlayer($game, $session, $this->nickname($session, $nickname), $seat);

        return $game->fresh(['players.tableSession.diningTable']);
    }

    public function leave(Game $game, TableSession $session): Game
    {
        $this->assertGamesEnabled();

        return DB::transaction(function () use ($game, $session) {
            $player = GamePlayer::query()
                ->where('game_id', $game->id)
                ->where('table_session_id', $session->id)
                ->first();
            if (! $player) {
                return $game->fresh(['players']);
            }
            $player->delete();

            $remaining = GamePlayer::query()->where('game_id', $game->id)->count();
            if ($remaining === 0 || $session->id === $game->host_table_session_id) {
                $game->forceFill([
                    'status' => GameStatus::Abandoned,
                    'finished_at' => now(),
                ])->save();
            }

            return $game->fresh(['players']);
        });
    }

    /**
     * @param  array{to_table_label?: string|null}  $data
     */
    public function invite(Game $game, TableSession $from, array $data): GameInvite
    {
        $this->assertGamesEnabled();
        $this->requirePlayer($game, $from);

        $toId = null;
        if (! empty($data['to_table_label'])) {
            $table = DiningTable::query()
                ->where('label', $data['to_table_label'])
                ->where('is_active', true)
                ->first();
            if (! $table) {
                throw ValidationException::withMessages(['to_table_label' => ['Table not found.']]);
            }
            $toSession = TableSession::query()
                ->active()
                ->where('dining_table_id', $table->id)
                ->orderByDesc('opened_at')
                ->first();
            $toId = $toSession?->id;
            if (! $toId) {
                throw ValidationException::withMessages(['to_table_label' => ['No active session at that table.']]);
            }
        }

        return GameInvite::query()->create([
            'game_id' => $game->id,
            'from_table_session_id' => $from->id,
            'to_table_session_id' => $toId,
            'status' => GameInviteStatus::Pending,
            'expires_at' => now()->addMinutes(10),
        ]);
    }

    public function ready(Game $game, TableSession $session): Game
    {
        $this->assertGamesEnabled();

        return DB::transaction(function () use ($game, $session) {
            $player = $this->requirePlayer($game, $session);
            $player->forceFill([
                'is_ready' => true,
                'last_seen_at' => now(),
                'is_connected' => true,
            ])->save();

            $game->load('players');
            $allReady = $game->players->count() >= 2
                && $game->players->every(fn (GamePlayer $p) => $p->is_ready);

            if ($allReady && $game->status === GameStatus::Lobby) {
                $engine = $this->engines->resolve($game->game_type);
                $seats = $game->players->sortBy('joined_at')->values()->map(fn (GamePlayer $p) => $p->seat)->all();
                $state = $engine->newState([
                    'seats' => $seats,
                    'player_count' => count($seats),
                ]);
                $first = $game->players->firstWhere('seat', $state['turn_seat'] ?? $seats[0]);

                $game->forceFill([
                    'status' => GameStatus::Active,
                    'state' => $state,
                    'version' => 0,
                    'turn_player_id' => $first?->id,
                    'started_at' => now(),
                ])->save();

                $this->broadcastGame($game->fresh(['players']));
            }

            return $game->fresh(['players.tableSession.diningTable']);
        });
    }

    /**
     * @param  array<string, mixed>  $move
     */
    public function move(Game $game, TableSession $session, array $move, int $expectedVersion): Game
    {
        $this->assertGamesEnabled();

        return DB::transaction(function () use ($game, $session, $move, $expectedVersion) {
            /** @var Game $locked */
            $locked = Game::query()->whereKey($game->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== GameStatus::Active) {
                throw ValidationException::withMessages(['game' => ['Game is not active.']]);
            }
            if ((int) $locked->version !== $expectedVersion) {
                throw new HttpException(409, 'Stale game version.');
            }

            $player = $this->requirePlayer($locked, $session);
            $player->forceFill(['last_seen_at' => now(), 'is_connected' => true])->save();

            if ($locked->turn_player_id && $locked->turn_player_id !== $player->id) {
                throw ValidationException::withMessages(['move' => ['Not your turn.']]);
            }

            $engine = $this->engines->resolve($locked->game_type);
            $state = $engine->applyMove($locked->state ?? [], $move, $player);

            $turnSeat = $state['turn_seat'] ?? null;
            $turnPlayer = $turnSeat
                ? GamePlayer::query()->where('game_id', $locked->id)->where('seat', $turnSeat)->first()
                : null;

            $updates = [
                'state' => $state,
                'version' => (int) $locked->version + 1,
                'turn_player_id' => $turnPlayer?->id,
            ];

            if ($engine->isFinished($state)) {
                $winnerSeat = $engine->winnerSeat($state);
                $winner = $winnerSeat
                    ? GamePlayer::query()->where('game_id', $locked->id)->where('seat', $winnerSeat)->first()
                    : null;
                $updates['status'] = GameStatus::Finished;
                $updates['finished_at'] = now();
                $updates['winner_player_id'] = $winner?->id;
            }

            $locked->forceFill($updates)->save();
            $fresh = $locked->fresh(['players.tableSession.diningTable']);
            $this->broadcastGame($fresh);

            return $fresh;
        });
    }

    /**
     * @param  array{open_to_play: bool, nickname?: string|null}  $data
     */
    public function updatePresence(TableSession $session, array $data): TableSession
    {
        $this->assertGamesEnabled();
        $nickname = isset($data['nickname']) ? $this->sanitizeNickname((string) $data['nickname']) : $session->game_nickname;

        $session->forceFill([
            'open_to_play' => (bool) $data['open_to_play'],
            'game_nickname' => $data['open_to_play'] ? ($nickname ?: 'Guest') : $session->game_nickname,
            'game_presence_at' => now(),
        ])->save();

        return $session->fresh();
    }

    public function show(Game $game, TableSession $session): Game
    {
        $this->assertGamesEnabled();
        $this->requirePlayer($game, $session);
        $this->touchPlayerPresence($session, $game);

        return $game->fresh(['players.tableSession.diningTable']);
    }

    /**
     * @return array<string, mixed>
     */
    public function gamePayload(Game $game, bool $includeState = true): array
    {
        $tenant = TenantContext::tenant();
        $showLabel = (bool) ($tenant?->show_table_label_in_games);

        $payload = [
            'id' => $game->id,
            'game_type' => $game->game_type->value,
            'status' => $game->status->value,
            'scope' => $game->scope->value,
            'max_players' => $game->max_players,
            'version' => $game->version,
            'turn_player_id' => $game->turn_player_id,
            'winner_player_id' => $game->winner_player_id,
            'started_at' => $game->started_at,
            'finished_at' => $game->finished_at,
            'players' => $game->players->map(function (GamePlayer $p) use ($showLabel) {
                $row = [
                    'id' => $p->id,
                    'display_name' => $p->display_name,
                    'seat' => $p->seat,
                    'is_ready' => $p->is_ready,
                    'is_connected' => $p->is_connected,
                    'table_session_id' => $p->table_session_id,
                ];
                if ($showLabel) {
                    $row['table_label'] = $p->tableSession?->diningTable?->label;
                }

                return $row;
            })->values()->all(),
        ];

        if ($includeState) {
            $payload['state'] = $game->state;
        }

        return $payload;
    }

    protected function addPlayer(Game $game, TableSession $session, string $nickname, string $seat): GamePlayer
    {
        $session->forceFill([
            'game_nickname' => $nickname,
            'game_presence_at' => now(),
        ])->save();

        return GamePlayer::query()->create([
            'game_id' => $game->id,
            'table_session_id' => $session->id,
            'display_name' => $nickname,
            'seat' => $seat,
            'is_ready' => false,
            'is_connected' => true,
            'joined_at' => now(),
            'last_seen_at' => now(),
        ]);
    }

    protected function requirePlayer(Game $game, TableSession $session): GamePlayer
    {
        $player = GamePlayer::query()
            ->where('game_id', $game->id)
            ->where('table_session_id', $session->id)
            ->first();
        if (! $player) {
            throw new HttpException(403, 'Not a participant in this game.');
        }

        return $player;
    }

    protected function nickname(TableSession $session, ?string $override): string
    {
        if (is_string($override) && trim($override) !== '') {
            return $this->sanitizeNickname($override);
        }
        if ($session->game_nickname) {
            return $session->game_nickname;
        }

        return 'Guest';
    }

    protected function sanitizeNickname(string $name): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $name) ?? '');
        $clean = mb_substr($clean, 0, 40);

        return $clean !== '' ? $clean : 'Guest';
    }

    protected function seatForIndex(GameType $type, int $index): string
    {
        return match ($type) {
            GameType::Chess => $index === 0 ? 'w' : 'b',
            GameType::Snooker => $index === 0 ? 'a' : 'b',
            GameType::Ludo => (string) $index,
        };
    }

    protected function touchPlayerPresence(TableSession $session, ?Game $game = null): void
    {
        $session->forceFill(['game_presence_at' => now()])->save();
        if ($game) {
            GamePlayer::query()
                ->where('game_id', $game->id)
                ->where('table_session_id', $session->id)
                ->update(['last_seen_at' => now(), 'is_connected' => true]);
        }
    }

    protected function broadcastGame(Game $game): void
    {
        $this->broadcasts->gameStateChanged([
            'tenant_id' => $game->tenant_id,
            'game_id' => $game->id,
            'version' => $game->version,
            'status' => $game->status->value,
            'game_type' => $game->game_type->value,
            'turn_player_id' => $game->turn_player_id,
            'state' => $game->state,
        ]);
    }
}
