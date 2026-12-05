<?php

namespace App\Console\Commands;

use App\Enums\SessionCloseReason;
use App\Models\TableSession;
use App\Models\Tenant;
use App\Services\TableSessionService;
use App\Support\TenantContext;
use Illuminate\Console\Command;

class ExpireTableSessionsCommand extends Command
{
    protected $signature = 'sessions:expire';

    protected $description = 'Close table sessions idle beyond the configured window after food delivery';

    public function handle(TableSessionService $sessions): int
    {
        $hours = (float) config('restora.sessions.idle_expire_hours_after_delivery', 4);
        $cutoff = now()->subHours($hours);
        $closed = 0;

        Tenant::query()->orderBy('id')->each(function (Tenant $tenant) use ($sessions, $cutoff, &$closed) {
            TenantContext::run($tenant, function () use ($sessions, $cutoff, &$closed) {
                $stale = TableSession::query()
                    ->active()
                    ->whereNotNull('food_delivered_at')
                    ->where('food_delivered_at', '<=', $cutoff)
                    ->get();

                foreach ($stale as $session) {
                    $sessions->close($session, SessionCloseReason::Expired, null);
                    $closed++;
                }
            });
        });

        $this->info("Expired {$closed} table session(s).");

        return self::SUCCESS;
    }
}
