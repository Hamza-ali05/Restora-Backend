<?php

namespace Tests\Feature\Games;

use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\Game;
use App\Models\TableSession;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

abstract class GamesTestCase extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;

    protected Floor $floor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create([
            'slug' => 'games-'.Str::lower(Str::random(6)),
            'is_active' => true,
            'games_enabled' => true,
            'show_table_label_in_games' => false,
            'restaurant_qr_token' => (string) Str::uuid(),
        ]);
        $this->floor = Floor::factory()->create(['tenant_id' => $this->tenant->id]);
    }

    /**
     * @return array{table: DiningTable, session: TableSession}
     */
    protected function openTable(string $label = 'T1'): array
    {
        $table = DiningTable::factory()->create([
            'tenant_id' => $this->tenant->id,
            'floor_id' => $this->floor->id,
            'label' => $label,
            'is_active' => true,
        ]);
        $session = TableSession::factory()->forTable($table)->withPartySize(2)->create([
            'guest_token' => (string) Str::uuid(),
        ]);

        return ['table' => $table, 'session' => $session];
    }

    /**
     * @return array<string, string>
     */
    protected function tenantHeaders(?Tenant $tenant = null): array
    {
        $tenant ??= $this->tenant;

        return [
            'X-Tenant-Slug' => $tenant->slug,
            'Origin' => 'http://'.$tenant->slug.'.localhost:5173',
            'Referer' => 'http://'.$tenant->slug.'.localhost:5173/',
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function guestHeaders(TableSession $session, ?Tenant $tenant = null): array
    {
        return [
            ...$this->tenantHeaders($tenant),
            'X-Guest-Token' => $session->guest_token,
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array{game: array<string, mixed>}
     */
    protected function createGame(TableSession $host, string $type = 'chess', array $extra = []): array
    {
        $response = $this->withHeaders($this->guestHeaders($host))
            ->postJson('/api/public/games', [
                'guest_token' => $host->guest_token,
                'game_type' => $type,
                'scope' => $extra['scope'] ?? 'any_table',
                'max_players' => $extra['max_players'] ?? 2,
                'nickname' => $extra['nickname'] ?? 'Host',
            ])
            ->assertCreated();

        return $response->json();
    }

    protected function joinGame(string $gameId, TableSession $session, string $nickname = 'Guest'): void
    {
        $this->withHeaders($this->guestHeaders($session))
            ->postJson('/api/public/games/'.$gameId.'/join', [
                'guest_token' => $session->guest_token,
                'nickname' => $nickname,
            ])
            ->assertOk();
    }

    protected function readyAll(Game $game, TableSession ...$sessions): Game
    {
        foreach ($sessions as $session) {
            $this->withHeaders($this->guestHeaders($session))
                ->postJson('/api/public/games/'.$game->id.'/ready', [
                    'guest_token' => $session->guest_token,
                ])
                ->assertOk();
        }

        return TenantContext::run($this->tenant, fn () => $game->fresh(['players']));
    }
}
