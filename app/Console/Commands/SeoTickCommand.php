<?php

namespace App\Console\Commands;

use App\Services\Automation\AutomationEngine;
use Illuminate\Console\Command;

/**
 * Called every minute by the Laravel scheduler (which the host's cron triggers via `schedule:run`).
 * Records the heartbeat, dispatches a due weekly slot and advances open cycles within a time budget.
 */
class SeoTickCommand extends Command
{
    protected $signature = 'seo:tick {--source=cron : cron|test|cli} {--no-dispatch : Only record the heartbeat}';

    protected $description = 'Scheduler tick: heartbeat, weekly dispatch, bounded processing of due automation cycles';

    public function handle(AutomationEngine $engine): int
    {
        $source = in_array($this->option('source'), ['cron', 'test', 'cli'], true) ? $this->option('source') : 'cli';
        $r = $engine->tick($source, ! $this->option('no-dispatch'));
        $this->line("Tick ({$source}): dispatched {$r['dispatched']} slot(s), {$r['created']} new cycle(s), {$r['processed']} cycle(s) processed.");

        return self::SUCCESS;
    }
}
