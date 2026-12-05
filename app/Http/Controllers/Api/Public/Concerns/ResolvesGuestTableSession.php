<?php

namespace App\Http\Controllers\Api\Public\Concerns;

use App\Models\TableSession;
use Illuminate\Http\Request;

trait ResolvesGuestTableSession
{
    protected function resolveGuestSession(Request $request): TableSession
    {
        $guestToken = (string) ($request->input('guest_token')
            ?: $request->query('guest_token')
            ?: $request->header('X-Guest-Token')
            ?: '');

        $sessionId = (string) ($request->input('table_session_id')
            ?: $request->query('table_session_id')
            ?: '');

        abort_if($guestToken === '', 422, 'guest_token is required.');

        $query = TableSession::query()->where('guest_token', $guestToken)->active();
        if ($sessionId !== '') {
            $query->whereKey($sessionId);
        }

        return $query->orderByDesc('opened_at')->firstOrFail();
    }
}
