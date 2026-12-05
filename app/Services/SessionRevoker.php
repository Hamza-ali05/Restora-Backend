<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class SessionRevoker
{
    public function revokeAll(User $user): void
    {
        DB::table('sessions')->where('user_id', $user->id)->delete();
    }

    public function revokeOthers(User $user, ?string $excludeSessionId): void
    {
        $query = DB::table('sessions')->where('user_id', $user->id);

        if ($excludeSessionId) {
            $query->where('id', '!=', $excludeSessionId);
        }

        $query->delete();
    }
}
