<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\SeatingEngine;
use App\Support\TenantContext;
use Illuminate\Console\Command;

class ProcessQueueCommand extends Command
{
    protected $signature = 'queue:process';

    protected $description = 'Expire queue holds and reassign waiting guests when tables free up';

    public function handle(SeatingEngine $engine): int
    {
        $assigned = 0;
        $expired = 0;

        Tenant::query()->orderBy('id')->each(function (Tenant $tenant) use ($engine, &$assigned, &$expired) {
            TenantContext::run($tenant, function () use ($engine, &$assigned, &$expired) {
                $expired += $engine->expireHolds();
                $assigned += $engine->reassign();
            });
        });

        $this->info("Expired {$expired} hold(s); reassigned {$assigned} waiting guest(s).");

        return self::SUCCESS;
    }
}
