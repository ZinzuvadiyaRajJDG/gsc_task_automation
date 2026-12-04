<?php

namespace App\Console\Commands;

use App\Models\AutomationCycle;
use App\Services\Automation\AutomationEngine;
use Illuminate\Console\Command;

/**
 * Runs the weekly analysis for the latest scheduled slot NOW, for every client with automation enabled, using the same
 * engine as the scheduler (same date selection, same pipeline, same idempotency). Safe to run repeatedly.
 */
class WeeklyAnalysisCommand extends Command
{
    protected $signature = 'seo:weekly-analysis {--client= : Only this client ID} {--budget=300 : Seconds of work before stopping (the rest continues on the next tick)} {--force : Run even if automation is switched off globally}';

    protected $description = 'Run the weekly SEO analysis for all automation-enabled clients (Friday–Thursday vs the week before, by default)';

    public function handle(AutomationEngine $engine): int
    {
        $s = $engine->settings();
        if (! $s->enabled && ! $this->option('force')) {
            $this->warn('Automation is switched off (Settings → Automation). Use --force to run anyway.');

            return self::FAILURE;
        }
        $only = $this->option('client') ? (int) $this->option('client') : null;
        $r = $engine->runNow(null, null, (int) $this->option('budget'), $only);
        $p = $r['periods'];
        $this->info("Periods: {$p->currentStart}..{$p->currentEnd} vs {$p->previousStart}..{$p->previousEnd}");
        $this->line("{$r['created']} new cycle(s), {$r['existing']} already existed, {$r['skipped']} skipped; {$r['worked']} processed.");

        $cycles = AutomationCycle::query()->with('client')->whereDate('current_start', $p->currentStart)->whereDate('current_end', $p->currentEnd)
            ->when($only, fn ($q) => $q->where('client_id', $only))->orderBy('id')->get();
        $failed = false;
        foreach ($cycles as $c) {
            $this->line(sprintf('  #%d %-30s %-18s %s', $c->id, mb_strimwidth($c->client->name ?? '?', 0, 30, '…'), $c->label(), $c->reason ? mb_strimwidth($c->reason, 0, 80, '…') : ''));
            $failed = $failed || in_array($c->status, ['failed'], true);
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
