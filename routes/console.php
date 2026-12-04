<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
| The host's cron job runs `php artisan schedule:run` (every 1-5 minutes). That is the ONLY cron entry needed.
| seo:tick records the heartbeat, dispatches the weekly slot when due (Monday 09:00 Asia/Kolkata by default,
| configurable in Settings -> Automation) and advances open cycles within a bounded time budget.
*/
Schedule::command('seo:tick --source=cron')->everyMinute()->withoutOverlapping(10);
Schedule::command('seo:prune-logs')->dailyAt('03:30')->withoutOverlapping(30);
