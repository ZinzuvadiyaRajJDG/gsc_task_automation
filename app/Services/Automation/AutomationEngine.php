<?php

namespace App\Services\Automation;

use App\Exceptions\AnalysisBusyException;
use App\Models\AnalysisRun;
use App\Models\AutomationCycle;
use App\Models\AutomationSetting;
use App\Models\Client;
use App\Models\GscConnection;
use App\Models\SeoOpportunity;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Analysis\AnalysisPipeline;
use App\Services\Gsc\ComparisonPeriods;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Throwable;

/**
 * The weekly automation engine. Everything here is driven by a "tick" (the host's cron calls `schedule:run` every few
 * minutes). A tick: records a heartbeat, dispatches the due weekly slot (one cycle row per client and intended periods,
 * so repeating a tick can never duplicate work), then advances open cycles within a wall-clock budget.
 *
 * Each client is independent: an exception or failure in one cycle never blocks the others.
 */
class AutomationEngine
{
    /** Generation failures worth another automatic attempt. Credential/model/budget/blocked problems are not. */
    private const RETRYABLE_GENERATION = ['quota', 'timeout', 'server', 'incomplete', 'empty', 'invalid'];

    public function __construct(private AnalysisPipeline $pipeline, private ActivityLogger $log) {}

    // ------------------------------------------------------------------ settings & schedule

    public function settings(): AutomationSetting
    {
        return AutomationSetting::query()->first() ?? AutomationSetting::create([])->fresh();
    }

    private function now(?CarbonImmutable $now = null): CarbonImmutable
    {
        return $now ?? CarbonImmutable::now();
    }

    /** The most recent scheduled occurrence at or before $now (in the scheduling timezone). */
    public function latestSlot(AutomationSetting $s, ?CarbonImmutable $now = null): CarbonImmutable
    {
        $local = $this->now($now)->setTimezone($s->timezone);
        [$h, $m] = array_map('intval', explode(':', $s->run_time));
        $dow = $this->weekday($s->run_day);
        for ($i = 0; $i < 8; $i++) {
            $d = $local->subDays($i)->setTime($h, $m, 0);
            if ($d->dayOfWeek === $dow && $d->lte($local)) {
                return $d;
            }
        }
        throw new \LogicException('Could not compute the latest scheduled slot.');
    }

    public function nextSlot(AutomationSetting $s, ?CarbonImmutable $now = null): CarbonImmutable
    {
        $local = $this->now($now)->setTimezone($s->timezone);
        [$h, $m] = array_map('intval', explode(':', $s->run_time));
        $dow = $this->weekday($s->run_day);
        for ($i = 0; $i < 9; $i++) {
            $d = $local->addDays($i)->setTime($h, $m, 0);
            if ($d->dayOfWeek === $dow && $d->gt($local)) {
                return $d;
            }
        }
        throw new \LogicException('Could not compute the next scheduled slot.');
    }

    private function weekday(string $name): int
    {
        return ['sunday' => 0, 'monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6][$name] ?? 1;
    }

    /**
     * Persist validated settings. Turning automation on (or moving the schedule) never fires a slot that is already in the
     * past: the baseline is set to the latest passed occurrence so only FUTURE slots dispatch. Use Run Now for an immediate run.
     */
    public function saveSettings(array $data, ?User $by = null, ?CarbonImmutable $now = null): AutomationSetting
    {
        $s = $this->settings();
        $before = $s->only(array_keys($data));
        $scheduleChanged = ($data['enabled'] ?? $s->enabled) && (
            ! $s->enabled || $s->run_day !== ($data['run_day'] ?? $s->run_day) || $s->run_time !== ($data['run_time'] ?? $s->run_time) || $s->timezone !== ($data['timezone'] ?? $s->timezone)
        );
        $s->fill($data)->save();
        if ($scheduleChanged) {
            $s->update(['last_slot_at' => $this->latestSlot($s, $now)->setTimezone(config('app.timezone'))]);
        }
        $changes = [];
        foreach ($data as $k => $v) {
            if ((string) json_encode($before[$k] ?? null) !== (string) json_encode($s->$k)) {
                $changes[$k] = ['from' => $before[$k] ?? null, 'to' => $s->$k];
            }
        }
        $this->log->log('settings.automation_updated', 'success', 'Automation settings saved', ['changes' => $changes], null, null, $by?->id);

        return $s->fresh();
    }

    // ------------------------------------------------------------------ health

    /** @return array{state:string,label:string,detail:string} derived ONLY from recorded heartbeats, never assumed */
    public function health(AutomationSetting $s, ?CarbonImmutable $now = null): array
    {
        $now = $this->now($now);
        $interval = (int) config('automation.cron_interval_minutes');
        $hb = $s->last_cron_heartbeat_at;
        if (! $hb) {
            return ['state' => 'unknown', 'label' => 'No cron heartbeat yet', 'detail' => 'The scheduler has never been seen running from cron. Add the cPanel cron job; "Test Scheduler" does not count as cron evidence.'];
        }
        $age = (int) $hb->diffInMinutes($now, true);
        if ($age <= $interval * 3) {
            return ['state' => 'healthy', 'label' => 'Healthy', 'detail' => 'Last cron heartbeat '.$hb->setTimezone($s->timezone)->format('D j M H:i').' ('.$age.' min ago).'];
        }

        return ['state' => 'stale', 'label' => 'Stale', 'detail' => 'Last cron heartbeat was '.$age.' minutes ago (expected about every '.$interval.' min). Check the cPanel cron job.'];
    }

    // ------------------------------------------------------------------ tick

    /**
     * @param  string  $source  cron | test | cli | web
     * @return array{dispatched:int,created:int,processed:int,source:string,slot:?string,caught_up:bool}
     */
    public function tick(string $source = 'cron', bool $dispatch = true, ?CarbonImmutable $now = null): array
    {
        $now = $this->now($now);
        $s = $this->settings();
        $started = microtime(true);

        $beat = ['last_heartbeat_at' => $now, 'last_tick_source' => $source];
        if ($source === 'cron') {
            $beat['last_cron_heartbeat_at'] = $now;
        }
        $s->update($beat);
        if (! $s->last_heartbeat_logged_at || $s->last_heartbeat_logged_at->lt($now->subMinutes(60))) {
            $this->log->log('scheduler.heartbeat', 'info', "Scheduler tick ({$source})", ['source' => $source]);
            $s->update(['last_heartbeat_logged_at' => $now]);
        }

        $out = ['dispatched' => 0, 'created' => 0, 'processed' => 0, 'source' => $source, 'slot' => null, 'caught_up' => false];
        if (! $dispatch || ! $s->enabled) {
            return $out;
        }

        $slot = $this->latestSlot($s, $now);
        if (! $s->last_slot_at || $slot->gt($s->last_slot_at)) {
            $late = (int) $slot->diffInMinutes($now, true);
            $out['caught_up'] = $late > max(15, (int) config('automation.cron_interval_minutes') * 2);
            $r = $this->dispatchSlot($slot, $source);
            $s->update(['last_slot_at' => $slot->setTimezone(config('app.timezone')), 'last_scheduled_at' => $now]);
            $out['dispatched'] = 1;
            $out['created'] = $r['created'];
            $out['slot'] = $slot->toIso8601String();
            $this->log->log('scheduler.dispatch', 'info', 'Weekly slot '.$slot->format('D j M Y H:i T').' dispatched'.($out['caught_up'] ? " (caught up {$late} min late)" : ''), ['created' => $r['created'], 'existing' => $r['existing'], 'skipped' => $r['skipped'], 'late_minutes' => $late, 'method' => $s->comparison_method, 'source' => $source]);
        }

        $out['processed'] = $this->processDue($now, (int) config('automation.tick_budget_seconds') - (int) (microtime(true) - $started));

        return $out;
    }

    /**
     * Create (idempotently) one cycle per eligible client for the intended periods of $slot.
     *
     * @return array{created:int,existing:int,skipped:int,periods:ComparisonPeriods}
     */
    public function dispatchSlot(CarbonImmutable $slot, string $source, ?int $onlyClient = null): array
    {
        $s = $this->settings();
        $p = WeeklyWindowSelector::periodsFor($slot, $s->comparison_method);
        $created = $existing = $skipped = 0;

        $clients = Client::query()->with('gscConnection')->where('status', Client::STATUS_ACTIVE)->where('automation_enabled', true)
            ->when($onlyClient, fn ($q) => $q->where('id', $onlyClient))->orderBy('id')->get();

        foreach ($clients as $client) {
            $connected = $client->gscConnection?->isConnected();
            $attrs = [
                'client_id' => $client->id, 'current_start' => $p->currentStart, 'current_end' => $p->currentEnd,
                'previous_start' => $p->previousStart, 'previous_end' => $p->previousEnd,
            ];
            try {
                $cycle = AutomationCycle::create($attrs + [
                    'method' => $s->comparison_method, 'slot_at' => $slot->setTimezone(config('app.timezone')), 'source' => $source,
                    'status' => $connected ? 'pending' : 'skipped',
                    'reason' => $connected ? null : 'Search Console is not connected for this client, so no analysis was attempted.',
                    'failure_kind' => $connected ? null : 'gsc_config', 'permanent' => ! $connected, 'finished_at' => $connected ? null : now(),
                ]);
            } catch (QueryException) {
                $existing++;   // this client and these exact periods already have a cycle: never a second one

                continue;
            }
            $created++;
            if (! $connected) {
                $skipped++;
                $this->log->log('scheduler.client_skipped', 'failure', "{$client->name} skipped: Search Console is not connected", ['periods' => $p->toArray()], $client, $cycle);
            }
        }

        return ['created' => $created, 'existing' => $existing, 'skipped' => $skipped, 'periods' => $p];
    }

    /** Advance every open cycle that is due, until the wall-clock budget is used. Returns how many cycles were worked on. */
    public function processDue(?CarbonImmutable $now = null, int $budgetSeconds = 40, ?int $onlyClient = null): int
    {
        $now = $this->now($now);
        $deadline = microtime(true) + max(5, $budgetSeconds);
        $worked = 0;

        $cycles = AutomationCycle::query()
            ->where(fn ($q) => $q->whereIn('status', ['pending', 'running'])->orWhere(fn ($w) => $w->whereIn('status', ['waiting_for_data', 'retry_wait'])->where('next_attempt_at', '<=', $now)))
            ->when($onlyClient, fn ($q) => $q->where('client_id', $onlyClient))
            ->orderBy('id')->pluck('id');

        foreach ($cycles as $id) {
            if (microtime(true) >= $deadline) {
                break; // the rest continue on the next tick
            }
            $cycle = AutomationCycle::find($id);
            if (! $cycle) {
                continue;
            }
            try {
                $this->processCycle($cycle, $deadline, $now);
            } catch (Throwable $e) {
                // Isolation: one client's failure must never stop the others.
                report($e);
                $this->settle($cycle->fresh(), 'failed', 'Unexpected error while processing this client: '.substr(preg_replace('/(key|token|secret|password)=\S+/i', '$1=[redacted]', $e->getMessage()), 0, 200), 'unexpected', false);
            }
            $worked++;
        }

        return $worked;
    }

    // ------------------------------------------------------------------ one cycle

    public function processCycle(AutomationCycle $c, float $deadline, ?CarbonImmutable $now = null): AutomationCycle
    {
        $now = $this->now($now);
        $s = $this->settings();
        $client = $c->client()->with('gscConnection')->first();
        $p = $c->periods();

        if (! $client || ! $client->isActive()) {
            return $this->settle($c, 'skipped', 'The client is inactive.', 'inactive', true);
        }

        $run = $c->analysisRun;
        if ($run && ! $this->pipeline->isTerminal($run)) {
            $this->pipeline->releaseStale($client);
            $run = $run->fresh();
        }

        $needsFetch = ! $run || ($this->pipeline->isTerminal($run) && in_array($c->status, ['retry_wait', 'waiting_for_data'], true));
        if ($needsFetch && ! $client->gscConnection?->isConnected()) {
            return $this->settle($c, 'failed', 'Search Console is not connected for this client (credentials revoked or removed). Reconnect it, then retry.', 'gsc_config', true);
        }

        if (! $run) {
            if ($c->slot_at && $now->gt($c->slot_at->addHours((int) config('automation.wait_expiry_hours')))) {
                return $this->settle($c, 'failed', 'Gave up: the data did not become final within '.config('automation.wait_expiry_hours').' hours of the scheduled time.', $c->failure_kind ?? 'data_not_final', true);
            }
            if ($problem = WeeklyWindowSelector::finalityProblem($p, $now)) {
                return $this->wait($c, $problem['reason'], $problem['available_at']->max($now->addMinutes(max(5, $s->retry_interval_minutes))), 'data_not_final');
            }
            $existing = AnalysisRun::where('client_id', $client->id)->whereDate('current_start', $p->currentStart)->whereDate('current_end', $p->currentEnd)
                ->whereDate('previous_start', $p->previousStart)->whereDate('previous_end', $p->previousEnd)->whereIn('status', ['queued', 'running', 'completed', 'partial'])->orderByDesc('id')->first();
            try {
                if ($existing) {
                    $run = $existing;
                    $c->update(['analysis_run_id' => $run->id, 'reason' => "Analysis #{$run->id} already existed for these dates and was adopted; no duplicate run was created."]);
                } else {
                    $run = $this->pipeline->start($client, $p, 'web', null, 'scheduled', ['require_final' => true, 'task_cap' => (int) $s->task_cap]);
                    $c->update(['analysis_run_id' => $run->id, 'attempts' => $c->attempts + 1, 'reason' => null]);
                }
            } catch (AnalysisBusyException) {
                return $this->wait($c, 'Another analysis is running for this client; will try again shortly.', $now->addMinutes(10), 'busy', 'retry_wait');
            } catch (InvalidArgumentException $e) {
                return $this->settle($c, 'failed', $e->getMessage(), 'invalid', true);
            }
            $c->update(['status' => 'running', 'last_attempt_at' => $now]);
        } elseif ($this->pipeline->isTerminal($run) && in_array($c->status, ['retry_wait', 'waiting_for_data'], true)) {
            $kind = $run->summary['failure_kind'] ?? null;
            if ($kind === 'data_not_final' && $run->retry_count > 0) {
                $run->decrement('retry_count'); // waiting for Google is not a failed retry; do not burn the run's retry budget
            }
            try {
                $run = $this->pipeline->retry($run);
            } catch (AnalysisBusyException) {
                return $this->wait($c, 'Another analysis is running for this client; will try again shortly.', $now->addMinutes(10), 'busy', 'retry_wait');
            } catch (InvalidArgumentException $e) {
                return $this->settle($c, 'failed', $e->getMessage(), $kind ?? 'invalid', true);
            }
            if ($kind !== 'data_not_final') {
                $c->attempts++;
            }
            $c->update(['status' => 'running', 'attempts' => $c->attempts, 'last_attempt_at' => $now, 'next_attempt_at' => null]);
        } else {
            $c->update(['status' => 'running']);
        }

        // Bounded work: advance until finished, out of budget, or no progress (another process holds the run lock).
        $last = null;
        $same = 0;
        for ($i = 0; $i < 60 && ! $this->pipeline->isTerminal($run) && microtime(true) < $deadline; $i++) {
            $run = $this->pipeline->advance($run);
            $sig = $run->stage.'|'.$run->updated_at?->timestamp.'|'.SeoOpportunity::where('analysis_run_id', $run->id)->where('generation_status', 'pending')->count();
            $same = $sig === $last ? $same + 1 : 0;
            if ($same >= 2) {
                break; // no visible progress: another process holds the run lock; continue on the next tick
            }
            $last = $sig;
        }
        if (! $this->pipeline->isTerminal($run)) {
            return $c->fresh(); // continues on the next tick
        }

        return $this->finalise($c->fresh(), $run, $now);
    }

    private function finalise(AutomationCycle $c, AnalysisRun $run, CarbonImmutable $now): AutomationCycle
    {
        $s = $this->settings();
        $kind = $run->summary['failure_kind'] ?? null;
        $permanent = (bool) ($run->summary['permanent'] ?? false);
        $reason = $run->error_summary;

        if ($run->status === 'completed') {
            $this->settle($c, 'completed', $c->reason, null, false);
            $s->update(['last_success_at' => $now]);

            return $c->fresh();
        }

        if ($run->status === 'failed') {
            if ($kind === 'data_not_final') {
                $first = $run->summary['first_incomplete_date'] ?? null;
                $n = max(1, (int) $c->attempts);
                $delay = $now->addMinutes(min((int) config('automation.max_backoff_minutes'), $s->retry_interval_minutes * (2 ** min(3, $n))));

                return $this->wait($c, $reason ?: 'Search Console data is not final yet.', $delay, 'data_not_final', 'waiting_for_data', $first);
            }
            if (! $permanent && $s->retry_enabled && $c->attempts <= $s->retry_attempts) {
                return $this->scheduleRetry($c, $reason, $kind, $now);
            }
            return $this->settle($c, 'failed', $reason, $kind, $permanent);
        }

        // partial: the data and opportunities are kept; some task drafts could not be generated.
        $retryable = $this->hasRetryableGenerationFailure($run);
        if ($retryable && $s->retry_enabled && $c->attempts <= $s->retry_attempts) {
            return $this->scheduleRetry($c, $reason, 'gemini_transient', $now);
        }
        $this->settle($c, 'partial', $reason, $run->ai_status === 'not_ready' ? 'gemini_not_ready' : 'gemini_failed', ! $retryable);
        $s->update(['last_failure_at' => $now]);

        return $c->fresh();
    }

    private function hasRetryableGenerationFailure(AnalysisRun $run): bool
    {
        return SeoOpportunity::where('analysis_run_id', $run->id)->where('status', 'selected')->where('generation_status', 'failed')
            ->where('generation_attempts', '<', config('analysis.max_generation_attempts'))
            ->whereIn('generation_error_kind', self::RETRYABLE_GENERATION)->exists();
    }

    private function scheduleRetry(AutomationCycle $c, ?string $reason, ?string $kind, CarbonImmutable $now): AutomationCycle
    {
        $s = $this->settings();
        $minutes = min((int) config('automation.max_backoff_minutes'), $s->retry_interval_minutes * (2 ** max(0, $c->attempts - 1)));
        $c->update(['status' => 'retry_wait', 'reason' => $reason, 'failure_kind' => $kind, 'permanent' => false, 'next_attempt_at' => $now->addMinutes($minutes)]);
        $this->log->log('scheduler.retry_scheduled', 'info', "Retry {$c->attempts} of {$s->retry_attempts} scheduled in {$minutes} min", ['kind' => $kind, 'error' => $reason], $c->client_id, $c);

        return $c->fresh();
    }

    private function wait(AutomationCycle $c, string $reason, CarbonImmutable $next, string $kind, string $status = 'waiting_for_data', ?string $firstIncomplete = null): AutomationCycle
    {
        $changed = $c->status !== $status || $c->reason !== $reason;
        $c->update(['status' => $status, 'reason' => $reason, 'failure_kind' => $kind, 'next_attempt_at' => $next]);
        if ($changed && $status === 'waiting_for_data') {
            $this->log->log('scheduler.waiting_for_data', 'info', "Waiting for final Search Console data; next check {$next->setTimezone(config('app.timezone'))->format('D j M H:i')}", ['reason' => $reason, 'first_incomplete_date' => $firstIncomplete, 'periods' => $c->periods()->toArray()], $c->client_id, $c);
        }

        return $c->fresh();
    }

    private function settle(AutomationCycle $c, string $status, ?string $reason, ?string $kind, bool $permanent): AutomationCycle
    {
        $c->update(['status' => $status, 'reason' => $reason, 'failure_kind' => $kind, 'permanent' => $permanent, 'finished_at' => now(), 'next_attempt_at' => null]);
        $ok = $status === 'completed';
        $this->log->log($ok ? 'scheduler.cycle_completed' : ($status === 'skipped' ? 'scheduler.client_skipped' : 'scheduler.cycle_failed'), $ok ? 'success' : 'failure', "Weekly analysis for ".($c->client?->name ?? 'client #'.$c->client_id).": {$c->label()}", array_filter(['kind' => $kind, 'error' => $reason, 'analysis_run_id' => $c->analysis_run_id, 'attempts' => $c->attempts]), $c->client_id, $c);
        if (! $ok && $status === 'failed') {
            $this->settings()->update(['last_failure_at' => now()]);
        }

        return $c->fresh();
    }

    // ------------------------------------------------------------------ manual actions (admin)

    /** Dispatch the latest slot's cycles now and work on them within a short budget; the rest continues on the next tick. */
    public function runNow(?User $by = null, ?CarbonImmutable $now = null, int $budget = 20, ?int $onlyClient = null): array
    {
        $now = $this->now($now);
        $s = $this->settings();
        $slot = $this->latestSlot($s, $now);
        $r = $this->dispatchSlot($slot, 'web', $onlyClient);
        $s->update(['last_scheduled_at' => $now]);
        $worked = $this->processDue($now, $budget, $onlyClient);
        $this->log->log('scheduler.run_now', 'info', 'Run Now: '.$r['created'].' new cycle(s), '.$r['existing'].' already existed', ['periods' => $r['periods']->toArray()], null, null, $by?->id);

        return $r + ['worked' => $worked];
    }

    /** Authorised manual retry of one cycle: same periods, no new cycle, no duplicate tasks. */
    public function retryCycle(AutomationCycle $c, ?User $by = null, int $budget = 20, ?CarbonImmutable $now = null): AutomationCycle
    {
        $now = $this->now($now);
        if (! in_array($c->status, ['failed', 'partial', 'waiting_for_data', 'retry_wait', 'skipped'], true)) {
            throw new InvalidArgumentException('Only failed, partial, skipped or waiting cycles can be retried.');
        }
        $c->update(['status' => 'retry_wait', 'permanent' => false, 'attempts' => 0, 'next_attempt_at' => $now, 'finished_at' => null]);
        $this->log->log('scheduler.manual_retry', 'info', "Manual retry of cycle #{$c->id}", [], $c->client_id, $c, $by?->id);

        return $this->processCycle($c->fresh(), microtime(true) + $budget, $now);
    }
}
