<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('sessions:expire')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('queue:process')->everyMinute()->withoutOverlapping();
Schedule::command('orders:check-sla')->everyMinute()->withoutOverlapping();
Schedule::command('games:prune')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('activity:prune')->daily()->withoutOverlapping();
Schedule::command('inventory:reconcile')->hourly()->withoutOverlapping();
