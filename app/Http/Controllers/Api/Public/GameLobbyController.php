<?php

namespace App\Http\Controllers\Api\Public;

use App\Enums\GameScope;
use App\Enums\GameType;
use App\Http\Controllers\Api\Public\Concerns\ResolvesGuestTableSession;
use App\Http\Controllers\Controller;
use App\Models\Game;
use App\Services\Games\GameLobbyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class GameLobbyController extends Controller
{
    use ResolvesGuestTableSession;

    public function __construct(protected GameLobbyService $games) {}

    public function lobby(Request $request): JsonResponse
    {
        $session = $this->resolveGuestSession($request);
        $data = $this->games->lobby($session);

        return response()->json($data);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'guest_token' => ['required', 'uuid'],
            'table_session_id' => ['nullable', 'uuid'],
            'game_type' => ['required', Rule::in(GameType::values())],
            'scope' => ['nullable', Rule::in(GameScope::values())],
            'max_players' => ['nullable', 'integer', 'min:2', 'max:4'],
            'nickname' => ['nullable', 'string', 'max:40'],
        ]);

        $session = $this->resolveGuestSession($request);
        $game = $this->games->create($session, $data);

        return response()->json(['game' => $this->games->gamePayload($game)], 201);
    }

    public function show(Request $request, string $game): JsonResponse
    {
        $multiplayer = Game::query()->find($game);
        if ($multiplayer) {
            $session = $this->resolveGuestSession($request);
            $multiplayer = $this->games->show($multiplayer, $session);

            return response()->json(['game' => $this->games->gamePayload($multiplayer)]);
        }

        // Legacy solo GamesHub sync uses the same path with a table_session id.
        return app(GameController::class)->show($request, $game);
    }

    public function join(Request $request, Game $game): JsonResponse
    {
        $request->validate([
            'guest_token' => ['required', 'uuid'],
            'nickname' => ['nullable', 'string', 'max:40'],
        ]);
        $session = $this->resolveGuestSession($request);
        $game = $this->games->join($game, $session, $request->input('nickname'));

        return response()->json(['game' => $this->games->gamePayload($game)]);
    }

    public function leave(Request $request, Game $game): JsonResponse
    {
        $request->validate(['guest_token' => ['required', 'uuid']]);
        $session = $this->resolveGuestSession($request);
        $game = $this->games->leave($game, $session);

        return response()->json(['game' => $this->games->gamePayload($game, includeState: false)]);
    }

    public function invite(Request $request, Game $game): JsonResponse
    {
        $data = $request->validate([
            'guest_token' => ['required', 'uuid'],
            'to_table_label' => ['nullable', 'string', 'max:40'],
        ]);
        $session = $this->resolveGuestSession($request);
        $invite = $this->games->invite($game, $session, $data);

        return response()->json([
            'invite' => [
                'id' => $invite->id,
                'game_id' => $invite->game_id,
                'to_table_session_id' => $invite->to_table_session_id,
                'status' => $invite->status->value,
                'expires_at' => $invite->expires_at,
            ],
        ], 201);
    }

    public function ready(Request $request, Game $game): JsonResponse
    {
        $request->validate(['guest_token' => ['required', 'uuid']]);
        $session = $this->resolveGuestSession($request);
        $game = $this->games->ready($game, $session);

        return response()->json(['game' => $this->games->gamePayload($game)]);
    }

    public function move(Request $request, Game $game): JsonResponse
    {
        $data = $request->validate([
            'guest_token' => ['required', 'uuid'],
            'expected_version' => ['required', 'integer', 'min:0'],
            'move' => ['required', 'array'],
        ]);
        $session = $this->resolveGuestSession($request);
        $game = $this->games->move($game, $session, $data['move'], (int) $data['expected_version']);

        return response()->json(['game' => $this->games->gamePayload($game)]);
    }
}
