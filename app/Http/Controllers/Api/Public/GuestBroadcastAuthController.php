<?php

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class GuestBroadcastAuthController extends Controller
{
    /**
     * Authorize private guest channels using guest_token / queue_token (no Sanctum user).
     */
    public function __invoke(Request $request): JsonResponse
    {
        $channelName = (string) $request->input('channel_name', '');
        $socketId = (string) $request->input('socket_id', '');

        if ($channelName === '' || $socketId === '') {
            return response()->json(['message' => 'channel_name and socket_id are required.'], 422);
        }

        if (! str_starts_with($channelName, 'private-guest.') && ! str_starts_with($channelName, 'presence-guest.')) {
            return response()->json(['message' => 'Only guest channels may use this endpoint.'], 403);
        }

        // Pusher/Reverb broadcasters refuse guarded channels without a user. Guest
        // channel callbacks accept null and authorize via tokens; provide a
        // transient unsaved User so the handshake can reach those callbacks.
        if ($request->user() === null) {
            $request->setUserResolver(static fn () => new User);
        }

        try {
            $response = Broadcast::auth($request);
        } catch (AccessDeniedHttpException|BroadcastException $e) {
            return response()->json(['message' => $e->getMessage() ?: 'Forbidden.'], 403);
        }

        if (is_string($response)) {
            $decoded = json_decode($response, true);

            return response()->json(is_array($decoded) ? $decoded : ['auth' => $response]);
        }

        if ($response instanceof JsonResponse) {
            return $response;
        }

        return response()->json($response);
    }
}
