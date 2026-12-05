<?php

namespace App\Console\Commands;

use App\Enums\GameStatus;
use App\Models\Game;
use App\Models\GameInvite;
use App\Models\GamePlayer;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Console\Command;

class PruneGamesCommand extends Command
{
    protected $signature = 'games:prune';

    protected $description = 'Abandon idle games and delete finished/abandoned games older than 24h';

    public function handle(): int
    {
        $abandoned = 0;
        $deleted = 0;

        Tenant::query()->orderBy('id')->each(function (Tenant $tenant) use (&$abandoned, &$deleted) {
            TenantContext::run($tenant, function () use (&$abandoned, &$deleted) {
                $idleBefore = now()->subMinutes(15);

                $idleGames = Game::query()
                    ->whereIn('status', [GameStatus::Lobby, GameStatus::Active])
                    ->where('updated_at', '<=', $idleBefore)
                    ->whereDoesntHave('players', function ($q) use ($idleBefore) {
                        $q->where('last_seen_at', '>', $idleBefore);
                    })
                    ->get();

                foreach ($idleGames as $game) {
                    $game->forceFill([
                        'status' => GameStatus::Abandoned,
                        'finished_at' => $game->finished_at ?? now(),
                    ])->save();
                    $abandoned++;
                }

                $staleIds = Game::query()
                    ->whereIn('status', [GameStatus::Finished, GameStatus::Abandoned])
                    ->where('updated_at', '<=', now()->subDay())
                    ->pluck('id');

                if ($staleIds->isNotEmpty()) {
                    GameInvite::query()->whereIn('game_id', $staleIds)->delete();
                    GamePlayer::query()->whereIn('game_id', $staleIds)->delete();
                    $deleted += Game::query()->whereIn('id', $staleIds)->delete();
                }
            });
        });

        $this->info("Abandoned {$abandoned}; deleted {$deleted}.");

        return self::SUCCESS;
    }
}
