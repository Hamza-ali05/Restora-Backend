<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use Illuminate\Console\Command;

class PruneActivityLogsCommand extends Command
{
    protected $signature = 'activity:prune';

    protected $description = 'Prune old activity logs (security events kept longer)';

    public function handle(): int
    {
        $retention = max(1, (int) config('restora.activity.retention_days', 180));
        $securityRetention = max($retention, (int) config('restora.activity.security_retention_days', 365));

        $generalCutoff = now()->subDays($retention);
        $securityCutoff = now()->subDays($securityRetention);
        $securityActions = ActivityLog::securityActions();

        $deleted = 0;

        // Non-security older than retention
        ActivityLog::query()
            ->where('created_at', '<', $generalCutoff)
            ->whereNotIn('action', $securityActions)
            ->where('action', 'not like', 'staff.invite_%')
            ->orderBy('created_at')
            ->select('id')
            ->chunkById(500, function ($chunk) use (&$deleted) {
                $ids = $chunk->pluck('id')->all();
                $deleted += ActivityLog::forcePruneIds($ids);
            });

        // Security older than security retention
        ActivityLog::query()
            ->where('created_at', '<', $securityCutoff)
            ->where(function ($q) use ($securityActions) {
                $q->whereIn('action', $securityActions)
                    ->orWhere('action', 'like', 'staff.invite_%');
            })
            ->orderBy('created_at')
            ->select('id')
            ->chunkById(500, function ($chunk) use (&$deleted) {
                $ids = $chunk->pluck('id')->all();
                $deleted += ActivityLog::forcePruneIds($ids);
            });

        $this->info("Pruned {$deleted} activity log(s).");

        return self::SUCCESS;
    }
}
