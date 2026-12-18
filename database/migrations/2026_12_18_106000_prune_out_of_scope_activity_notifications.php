<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Activity notifications are now role-scoped (managers get none; admins only see work
     * from managers and below). Remove earlier rows that were fanned out before that rule —
     * they carry no actor_role, so their origin cannot be checked. Super admin rows are kept.
     */
    public function up(): void
    {
        $userIds = DB::table('users')->whereNotIn('role', ['super_admin'])->pluck('id');

        DB::table('app_notifications')
            ->where('type', 'activity')
            ->whereIn('user_id', $userIds)
            ->where(function ($q) {
                $q->whereNull('data')->orWhereRaw("(data::jsonb ->> 'actor_role') IS NULL");
            })
            ->delete();
    }

    public function down(): void
    {
        // Pruned notifications are not restored.
    }
};
