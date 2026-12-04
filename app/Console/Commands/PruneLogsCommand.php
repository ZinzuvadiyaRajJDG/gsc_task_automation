<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use Illuminate\Console\Command;

/** Practical retention: heartbeats are short-lived, everything else is kept for LOG_RETENTION_DAYS (default 180). Rows are deleted in chunks. */
class PruneLogsCommand extends Command
{
    protected $signature = 'seo:prune-logs {--dry-run : Only count}';

    protected $description = 'Delete old activity-log rows (heartbeats after 14 days, everything else after the retention period)';

    public function handle(): int
    {
        $beat = now()->subDays((int) config('automation.heartbeat_retention_days'));
        $all = now()->subDays((int) config('automation.log_retention_days'));

        $q1 = ActivityLog::where('event', 'scheduler.heartbeat')->where('created_at', '<', $beat);
        $q2 = ActivityLog::where('created_at', '<', $all);
        if ($this->option('dry-run')) {
            $this->line('Would delete '.$q1->count().' heartbeat row(s) and '.$q2->count().' older row(s).');

            return self::SUCCESS;
        }

        $n = 0;
        foreach ([$q1, $q2] as $q) {
            while (($d = (clone $q)->limit(1000)->delete()) > 0) {
                $n += $d;
            }
        }
        $this->line("Deleted {$n} activity-log row(s).");

        return self::SUCCESS;
    }
}
