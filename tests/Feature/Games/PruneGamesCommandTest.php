<?php

namespace Tests\Feature\Games;

use App\Enums\GameStatus;
use App\Models\Game;
use App\Models\GameInvite;
use App\Models\GamePlayer;
use App\Support\TenantContext;
use Illuminate\Support\Carbon;

class PruneGamesCommandTest extends GamesTestCase
{
    public function test_prune_abandons_idle_and_deletes_stale_finished(): void
    {
        Carbon::setTestNow('2026-12-03 12:00:00');

        $host = $this->openTable('P1');
        $created = $this->createGame($host['session'], 'chess');
        $idleId = $created['game']['id'];

        TenantContext::run($this->tenant, function () use ($idleId) {
            GamePlayer::query()->where('game_id', $idleId)->update([
                'last_seen_at' => now()->subMinutes(20),
            ]);
            Game::query()->whereKey($idleId)->update([
                'updated_at' => now()->subMinutes(20),
            ]);
        });

        $finishedHost = $this->openTable('P2');
        $finished = $this->createGame($finishedHost['session'], 'chess');
        $finishedId = $finished['game']['id'];

        TenantContext::run($this->tenant, function () use ($finishedId, $finishedHost) {
            $game = Game::query()->findOrFail($finishedId);
            $game->forceFill([
                'status' => GameStatus::Finished,
                'finished_at' => now()->subDays(2),
                'updated_at' => now()->subDays(2),
            ])->save();

            GameInvite::query()->create([
                'game_id' => $finishedId,
                'from_table_session_id' => $finishedHost['session']->id,
                'to_table_session_id' => null,
                'status' => 'pending',
                'expires_at' => now()->subDay(),
            ]);
        });

        Carbon::setTestNow('2026-12-03 12:30:00');

        $this->artisan('games:prune')
            ->assertSuccessful();

        TenantContext::run($this->tenant, function () use ($idleId, $finishedId) {
            $idle = Game::query()->find($idleId);
            $this->assertNotNull($idle);
            $this->assertSame(GameStatus::Abandoned, $idle->status);

            $this->assertNull(Game::query()->find($finishedId));
            $this->assertSame(0, GamePlayer::query()->where('game_id', $finishedId)->count());
            $this->assertSame(0, GameInvite::query()->where('game_id', $finishedId)->count());
        });

        Carbon::setTestNow();
    }
}
