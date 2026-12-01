<?php

namespace App\Http\Controllers\Api\Public;

use App\Enums\GameType;
use App\Http\Controllers\Controller;
use App\Models\GameSession;
use App\Models\TableSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class GameController extends Controller
{
    public function show(Request $request, string $tableSession): JsonResponse
    {
        $session = $this->resolveSession($request, $tableSession);
        $gameType = $request->string('game')->toString() ?: GameType::Ludo->value;

        $game = GameSession::query()
            ->where('table_session_id', $session->id)
            ->where('game_type', $gameType)
            ->first();

        if (! $game) {
            $game = GameSession::query()->create([
                'tenant_id' => $session->tenant_id,
                'table_session_id' => $session->id,
                'game_type' => $gameType,
                'state' => $this->defaultState(GameType::from($gameType)),
                'status' => 'active',
            ]);
        }

        return response()->json(['game' => $this->payload($game)]);
    }

    public function update(Request $request, string $tableSession): JsonResponse
    {
        $session = $this->resolveSession($request, $tableSession);

        $data = $request->validate([
            'guest_token' => ['required', 'uuid'],
            'game_type' => ['required', Rule::in(GameType::values())],
            'state' => ['required', 'array'],
            'status' => ['nullable', 'string', 'max:40'],
        ]);

        $game = DB::transaction(function () use ($session, $data) {
            return GameSession::query()->updateOrCreate(
                [
                    'table_session_id' => $session->id,
                    'game_type' => $data['game_type'],
                ],
                [
                    'tenant_id' => $session->tenant_id,
                    'state' => $data['state'],
                    'status' => $data['status'] ?? 'active',
                ]
            );
        });

        return response()->json(['game' => $this->payload($game)]);
    }

    protected function resolveSession(Request $request, string $tableSessionId): TableSession
    {
        $guestToken = $request->string('guest_token')->toString()
            ?: $request->header('X-Guest-Token')
            ?: $request->input('guest_token');

        return TableSession::query()
            ->whereKey($tableSessionId)
            ->where('guest_token', $guestToken)
            ->where('status', 'open')
            ->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    protected function defaultState(GameType $type): array
    {
        return match ($type) {
            GameType::Ludo => [
                'players' => 2,
                'positions' => [0, 0, 0, 0],
                'turn' => 0,
                'dice' => null,
                'log' => ['Ludo board ready — roll to start.'],
            ],
            GameType::Chess => [
                'fen' => 'rnbqkbnr/pppppppp/8/8/8/8/PPPPPPPP/RNBQKBNR w KQkq - 0 1',
                'turn' => 'w',
                'moves' => [],
            ],
            GameType::Snooker => [
                'score_a' => 0,
                'score_b' => 0,
                'balls_potted' => [],
                'turn' => 'a',
            ],
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(GameSession $game): array
    {
        return [
            'id' => $game->id,
            'table_session_id' => $game->table_session_id,
            'game_type' => $game->game_type->value,
            'state' => $game->state,
            'status' => $game->status,
            'updated_at' => $game->updated_at,
        ];
    }
}
