<?php

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Api\Public\Concerns\ResolvesGuestTableSession;
use App\Http\Controllers\Controller;
use App\Services\Games\GameLobbyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TablePresenceController extends Controller
{
    use ResolvesGuestTableSession;

    public function __construct(protected GameLobbyService $games) {}

    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'guest_token' => ['required', 'uuid'],
            'table_session_id' => ['nullable', 'uuid'],
            'open_to_play' => ['required', 'boolean'],
            'nickname' => ['nullable', 'string', 'max:40'],
        ]);

        $session = $this->resolveGuestSession($request);
        $session = $this->games->updatePresence($session, $data);

        return response()->json([
            'presence' => [
                'table_session_id' => $session->id,
                'open_to_play' => $session->open_to_play,
                'nickname' => $session->game_nickname,
                'game_presence_at' => $session->game_presence_at,
            ],
        ]);
    }
}
