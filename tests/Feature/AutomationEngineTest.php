<?php

namespace Tests\Feature;

use App\Exceptions\GscException;
use App\Models\ActivityLog;
use App\Models\AnalysisRun;
use App\Models\AutomationCycle;
use App\Models\Client;
use App\Models\GscConnection;
use App\Models\SeoTask;
use App\Services\ActivityLogger;
use App\Services\Analysis\AnalysisPipeline;
use App\Services\Automation\AutomationEngine;
use App\Services\Automation\WeeklyWindowSelector;
use App\Services\Gsc\GscTransport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Steps 30-33: weekly engine, automatic dates, scheduler heartbeat, retries. Google and Gemini are test doubles. */
class AutomationEngineTest extends TestCase
{
    use RefreshDatabase;

    private const MONDAY = '2026-12-07 09:00:00';   // Asia/Kolkata

    private function engine(): AutomationEngine
    {
        return app(AutomationEngine::class);
    }

    private function tickAt(string $local, string $source = 'cron'): array
    {
        $this->travelTo($this->at($local));

        return $this->engine()->tick($source, true, $this->at($local));
    }

    private function dueAt(string $local): int
    {
        $this->travelTo($this->at($local));

        return $this->engine()->processDue($this->at($local));
    }

    private function at(string $local): CarbonImmutable
    {
        return CarbonImmutable::parse($local, 'Asia/Kolkata');
    }

    private function enable(array $over = []): void
    {
        $this->engine()->saveSettings($over + ['enabled' => true, 'run_day' => 'monday', 'run_time' => '09:00', 'timezone' => 'Asia/Kolkata', 'comparison_method' => 'friday_thursday', 'task_cap' => 3, 'retry_enabled' => true, 'retry_attempts' => 2, 'retry_interval_minutes' => 60], null, $this->at('2026-12-01 10:00'));
    }

    private function auto(array $attrs = []): Client
    {
        return $this->connectedClient($attrs + ['automation_enabled' => true]);
    }

    private function geminiEchoes(): void
    {
        $this->readyGemini();
        Http::swap(new Factory);
        Http::fake(function (Request $r) {
            $facts = json_decode($r->data()['contents'][0]['parts'][0]['text'], true);

            return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode([
                'opportunity_id' => $facts['opportunity']['id'], 'task_title' => 'Investigate change', 'finding' => 'Clicks changed between the two periods for this item.',
                'opportunity_explanation' => 'The verified data shows a change; the cause is not established and needs human investigation.',
                'proposed_actions' => ['Review the top queries for this page in Search Console.', 'Compare the snippet with current search intent.'],
                'verification_method' => 'Compare clicks for this item in the next weekly period.', 'data_gap_notes' => '',
            ])]]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 10]], 200);
        });
    }

    private function cycle(Client $c): ?AutomationCycle
    {
        return AutomationCycle::where('client_id', $c->id)->orderByDesc('id')->first();
    }

    // ----------------------------------------------------------------- Step 31: automatic dates

    public function test_default_window_for_monday_7_dec_2026_is_friday_to_thursday(): void
    {
        $p = WeeklyWindowSelector::periodsFor($this->at(self::MONDAY), 'friday_thursday');
        $this->assertSame(['2026-11-27', '2026-12-03', '2026-11-20', '2026-11-26'], [$p->currentStart, $p->currentEnd, $p->previousStart, $p->previousEnd]);
    }

    public function test_window_boundaries_month_year_and_leap_day(): void
    {
        $p = WeeklyWindowSelector::periodsFor($this->at('2027-01-04 09:00'), 'friday_thursday'); // year boundary
        $this->assertSame(['2026-12-25', '2026-12-31', '2026-12-18', '2026-12-24'], [$p->currentStart, $p->currentEnd, $p->previousStart, $p->previousEnd]);

        $p = WeeklyWindowSelector::periodsFor($this->at('2028-03-06 09:00'), 'friday_thursday'); // leap day inside the current window
        $this->assertSame(['2028-02-25', '2028-03-02', '2028-02-18', '2028-02-24'], [$p->currentStart, $p->currentEnd, $p->previousStart, $p->previousEnd]);

        $p = WeeklyWindowSelector::periodsFor($this->at('2028-03-13 09:00'), 'friday_thursday'); // previous window contains 29 Feb
        $this->assertSame('2028-02-25', $p->previousStart);
        $this->assertSame('2028-03-02', $p->previousEnd);

        $p = WeeklyWindowSelector::periodsFor($this->at('2026-03-02 09:00'), 'friday_thursday'); // non-leap February
        $this->assertSame(['2026-02-20', '2026-02-26', '2026-02-13', '2026-02-19'], [$p->currentStart, $p->currentEnd, $p->previousStart, $p->previousEnd]);
    }

    public function test_calendar_date_follows_the_scheduling_timezone_not_utc(): void
    {
        // Monday 00:30 IST is still Sunday in UTC and Pacific time: the window must still be keyed to the Monday schedule date.
        $p = WeeklyWindowSelector::periodsFor($this->at('2026-12-07 00:30'), 'friday_thursday');
        $this->assertSame('2026-12-03', $p->currentEnd);
    }

    public function test_other_methods(): void
    {
        $p = WeeklyWindowSelector::periodsFor($this->at(self::MONDAY), 'monday_sunday');
        $this->assertSame(['2026-11-30', '2026-12-06', '2026-11-23', '2026-11-29'], [$p->currentStart, $p->currentEnd, $p->previousStart, $p->previousEnd]);
        $p = WeeklyWindowSelector::periodsFor($this->at(self::MONDAY), 'latest_final');
        $this->assertSame('2026-12-04', $p->currentEnd, 'Monday 09:00 IST is Sunday evening in Pacific time; latest final reporting date is Friday');
        $this->expectException(\InvalidArgumentException::class);
        WeeklyWindowSelector::periodsFor($this->at(self::MONDAY), 'bogus');
    }

    public function test_finality_uses_reporting_timezone_and_lag_not_presence_of_rows(): void
    {
        $this->travelTo($this->at(self::MONDAY));
        $this->assertNull(WeeklyWindowSelector::finalityProblem(WeeklyWindowSelector::periodsFor($this->at(self::MONDAY), 'friday_thursday')));
        // Sunday's data (monday_sunday) is NOT final on Monday morning.
        $problem = WeeklyWindowSelector::finalityProblem(WeeklyWindowSelector::periodsFor($this->at(self::MONDAY), 'monday_sunday'));
        $this->assertNotNull($problem);
        $this->assertStringContainsString('2026-12-06', $problem['reason']);
        $this->assertSame('2026-12-08', $problem['available_at']->setTimezone('America/Los_Angeles')->toDateString());
    }

    // ----------------------------------------------------------------- Step 30/32: schedule and heartbeat

    public function test_slot_calculation(): void
    {
        $this->enable();
        $s = $this->engine()->settings();
        $this->assertSame('2026-12-07 09:00', $this->engine()->latestSlot($s, $this->at('2026-12-07 09:00'))->format('Y-m-d H:i'));
        $this->assertSame('2026-11-30 09:00', $this->engine()->latestSlot($s, $this->at('2026-12-07 08:59'))->format('Y-m-d H:i'));
        $this->assertSame('2026-12-07 09:00', $this->engine()->nextSlot($s, $this->at('2026-12-07 08:59'))->format('Y-m-d H:i'));
        $this->assertSame('2026-12-14 09:00', $this->engine()->nextSlot($s, $this->at('2026-12-07 09:00'))->format('Y-m-d H:i'));
        // The same instant expressed in UTC resolves to the same Kolkata slot.
        $this->assertSame('2026-12-07 09:00', $this->engine()->latestSlot($s, CarbonImmutable::parse('2026-12-07 03:30:00', 'UTC'))->format('Y-m-d H:i'));
    }

    public function test_disabled_automation_never_dispatches_but_still_records_a_heartbeat(): void
    {
        $this->auto();
        $r = $this->tickAt(self::MONDAY);
        $this->assertSame(0, $r['dispatched']);
        $this->assertSame(0, AutomationCycle::count());
        $this->assertNotNull($this->engine()->settings()->last_cron_heartbeat_at);
    }

    public function test_enabling_does_not_fire_a_slot_that_already_passed(): void
    {
        $this->auto();
        $this->engine()->saveSettings(['enabled' => true], null, $this->at('2026-12-09 12:00')); // Wednesday
        $r = $this->tickAt('2026-12-09 12:05');
        $this->assertSame(0, $r['dispatched'], 'Monday already passed; only future slots dispatch');
        $r = $this->tickAt('2026-12-14 09:01');
        $this->assertSame(1, $r['dispatched']);
    }

    public function test_heartbeat_health_comes_only_from_cron_ticks(): void
    {
        $e = $this->engine();
        $now = $this->at(self::MONDAY);
        $this->assertSame('unknown', $e->health($e->settings(), $now)['state']);

        $e->tick('test', false, $now);
        $this->assertSame('unknown', $e->health($e->settings()->fresh(), $now)['state'], 'a test trigger is not cron evidence');
        $this->assertSame('test', $e->settings()->last_tick_source);

        $e->tick('cron', false, $now);
        $this->assertSame('healthy', $e->health($e->settings()->fresh(), $now->addMinutes(10))['state']);
        $this->assertSame('stale', $e->health($e->settings()->fresh(), $now->addMinutes(30))['state']);
    }

    public function test_heartbeat_log_rows_are_throttled(): void
    {
        $now = $this->at(self::MONDAY);
        foreach (range(0, 5) as $i) {
            $this->engine()->tick('cron', false, $now->addMinutes($i));
        }
        $this->assertSame(1, ActivityLog::where('event', 'scheduler.heartbeat')->count());
        $this->engine()->tick('cron', false, $now->addMinutes(61));
        $this->assertSame(2, ActivityLog::where('event', 'scheduler.heartbeat')->count());
    }

    // ----------------------------------------------------------------- Step 30: engine behaviour

    public function test_monday_tick_runs_only_active_automation_enabled_clients_and_is_idempotent(): void
    {
        $this->fakeGsc();
        $this->geminiEchoes();
        $this->enable();
        $on = $this->auto(['name' => 'ON']);
        $off = $this->connectedClient(['name' => 'OFF', 'automation_enabled' => false]);
        $inactive = $this->auto(['name' => 'INACTIVE', 'status' => Client::STATUS_INACTIVE]);
        $unconnected = $this->client(['name' => 'NOCONN', 'automation_enabled' => true]);

        $r = $this->tickAt(self::MONDAY);
        $this->assertSame(1, $r['dispatched']);
        $this->assertNotNull($this->cycle($on));
        $this->assertNull($this->cycle($off));
        $this->assertNull($this->cycle($inactive));
        $this->assertSame('skipped', $this->cycle($unconnected)->status);
        $this->assertStringContainsString('not connected', $this->cycle($unconnected)->reason);

        $c = $this->cycle($on)->fresh();
        $this->assertContains($c->status, ['completed', 'partial']);
        $run = $c->analysisRun;
        $this->assertSame('scheduled', $run->trigger);
        $this->assertSame('2026-11-27', $run->current_start->toDateString());
        $this->assertSame('2026-11-20', $run->previous_start->toDateString());

        // Repeating the tick, the slot and the command creates nothing new.
        $runs = AnalysisRun::count();
        $tasks = SeoTask::count();
        $this->tickAt('2026-12-07 09:01');
        $this->tickAt('2026-12-07 09:02');
        $this->engine()->dispatchSlot($this->at(self::MONDAY), 'cli');
        $this->dueAt('2026-12-07 09:03');
        $this->assertSame(2, AutomationCycle::count());
        $this->assertSame($runs, AnalysisRun::count());
        $this->assertSame($tasks, SeoTask::count());
        $this->assertLessThanOrEqual(3, SeoTask::where('client_id', $on->id)->count());
    }

    public function test_missed_ticks_are_caught_up_once_for_the_same_intended_periods(): void
    {
        $this->fakeGsc();
        $this->geminiEchoes();
        $this->enable();
        $c = $this->auto();
        // Cron was down Monday: the first tick arrives Wednesday 15:00.
        $r = $this->tickAt('2026-12-09 15:00');
        $this->assertTrue($r['caught_up']);
        $this->assertSame('2026-12-03', $this->cycle($c)->current_end->toDateString(), 'dates are fixed by the schedule, not by when the catch-up ran');
        $this->assertSame(1, AutomationCycle::count());
        $this->assertSame(1, ActivityLog::where('event', 'scheduler.dispatch')->count());
        $this->assertStringContainsString('caught up', ActivityLog::where('event', 'scheduler.dispatch')->first()->description);
    }

    public function test_one_client_failing_never_blocks_the_others(): void
    {
        $real = $this->fakeGsc();
        $this->geminiEchoes();
        $this->enable();
        $bad = $this->auto(['name' => 'BAD']);
        $good = $this->auto(['name' => 'GOOD']);
        $bad->gscConnection->update(['property_identifier' => 'sc-domain:bad.test']);
        // Failure is driven by the property, so only the BAD client's requests fail.
        $this->app->instance(GscTransport::class, new class($real, 'sc-domain:bad.test') implements GscTransport
        {
            public function __construct(private $inner, private string $bad) {}

            public function listSites(GscConnection $c): array
            {
                return $this->inner->listSites($c);
            }

            public function query(GscConnection $c, string $property, array $body): array
            {
                if ($property === $this->bad) {
                    throw new GscException('Google rejected the credentials (401).', 'auth', 401);
                }

                return $this->inner->query($c, $property, $body);
            }

            public function inspectUrl(GscConnection $c, string $property, string $url): array
            {
                return $this->inner->inspectUrl($c, $property, $url);
            }
        });

        $this->tickAt(self::MONDAY);
        $b = $this->cycle($bad)->fresh();
        $g = $this->cycle($good)->fresh();
        $this->assertSame('failed', $b->status);
        $this->assertTrue($b->permanent, 'revoked credentials are not retried automatically');
        $this->assertSame('gsc_auth', $b->failure_kind);
        $this->assertSame(1, $b->attempts);
        $this->assertContains($g->status, ['completed', 'partial']);
    }

    // ----------------------------------------------------------------- Step 31: waiting for data

    public function test_not_final_data_waits_and_later_retries_the_same_periods_without_duplicates(): void
    {
        $this->fakeGsc();
        $this->geminiEchoes();
        $this->enable(['comparison_method' => 'monday_sunday']);
        $c = $this->auto();

        $this->tickAt(self::MONDAY);
        $cy = $this->cycle($c)->fresh();
        $this->assertSame('waiting_for_data', $cy->status);
        $this->assertNull($cy->analysis_run_id);
        $this->assertSame('2026-12-06', $cy->current_end->toDateString());
        $this->assertStringContainsString('not final', $cy->reason);
        $this->assertSame(0, AnalysisRun::count(), 'no analysis on provisional data');
        $this->assertSame(0, \DB::table('gsc_fetch_runs')->count(), 'not even a fetch was attempted');
        $id = $cy->id;
        $periods = $cy->periods()->key();

        // Repeated ticks before the data is final: still waiting, still one cycle, no new log spam.
        $this->tickAt('2026-12-07 10:30');
        $this->assertSame(1, ActivityLog::where('event', 'scheduler.waiting_for_data')->count());

        // Wednesday: Pacific date is Tuesday, latest final = Sunday. Same cycle, same periods, now analysed.
        $this->tickAt('2026-12-09 09:00');
        $cy = AutomationCycle::findOrFail($id);
        $this->assertContains($cy->status, ['completed', 'partial']);
        $this->assertSame($periods, $cy->periods()->key());
        $this->assertSame(1, AutomationCycle::count());
        $this->assertSame(1, AnalysisRun::count());
    }

    public function test_incomplete_data_reported_by_google_is_never_analysed_and_is_refetched_later(): void
    {
        $gsc = $this->fakeGsc();
        $this->geminiEchoes();
        $this->enable();
        $c = $this->auto();
        $gsc->firstIncompleteDate = '2026-12-03';   // Google says Thursday is still provisional, although our calendar says final

        $this->tickAt(self::MONDAY);
        $cy = $this->cycle($c)->fresh();
        $this->assertSame('waiting_for_data', $cy->status);
        $this->assertSame('data_not_final', $cy->failure_kind);
        $run = $cy->analysisRun;
        $this->assertSame('failed', $run->status);
        $this->assertSame(0, $run->opportunities_count, 'nothing was detected from provisional data');
        $this->assertSame(0, SeoTask::count());
        $this->assertNotNull($cy->next_attempt_at);

        // Not due yet: nothing happens.
        $this->dueAt('2026-12-07 09:10');
        $this->assertSame('waiting_for_data', $cy->fresh()->status);

        // Data finalises; the next due check re-fetches the same intended periods.
        $gsc->firstIncompleteDate = null;
        $this->dueAt('2026-12-07 14:00');
        $cy = $cy->fresh();
        $this->assertContains($cy->status, ['completed', 'partial']);
        $this->assertSame('2026-12-03', $cy->current_end->toDateString());
        $this->assertSame(1, AutomationCycle::count());
        $this->assertSame(1, AnalysisRun::count(), 'the same run resumed from fetching; no duplicate run');
    }

    public function test_waiting_cycle_expires_instead_of_waiting_forever(): void
    {
        $this->fakeGsc();
        $this->enable(['comparison_method' => 'monday_sunday']);
        $c = $this->auto();
        $this->tickAt(self::MONDAY);
        AutomationCycle::query()->update(['slot_at' => $this->at('2026-11-20 09:00')->utc()]);
        $this->dueAt('2026-12-09 09:00');
        $cy = $this->cycle($c)->fresh();
        $this->assertSame('failed', $cy->status);
        $this->assertStringContainsString('Gave up', $cy->reason);
    }

    // ----------------------------------------------------------------- Step 33: retries

    private function flakyGsc(int $failures, string $kind = 'transient'): object
    {
        $gsc = $this->fakeGsc();
        $state = (object) ['left' => $failures, 'calls' => 0];
        $gsc->beforeQuery = function () use ($state, $kind) {
            $state->calls++;
            if ($state->left > 0) {
                $state->left--;
                throw new GscException('Search Console service error (503).', $kind, 503);
            }
        };
        config(['gsc.retry_backoff_ms' => []]);   // no in-request retries: the scheduler's own bounded retry is under test

        return $state;
    }

    public function test_transient_google_failure_is_retried_with_backoff_then_succeeds(): void
    {
        $this->flakyGsc(1);
        $this->geminiEchoes();
        $this->enable();
        $c = $this->auto();

        $this->tickAt(self::MONDAY);
        $cy = $this->cycle($c)->fresh();
        $this->assertSame('retry_wait', $cy->status);
        $this->assertFalse($cy->permanent);
        $this->assertSame(1, $cy->attempts);
        $this->assertSame('2026-12-07 10:00', $cy->next_attempt_at->setTimezone('Asia/Kolkata')->format('Y-m-d H:i'), '60 minute interval, first backoff step');

        $this->dueAt('2026-12-07 09:30');
        $this->assertSame('retry_wait', $cy->fresh()->status, 'not due before the backoff has elapsed');

        $this->dueAt('2026-12-07 10:01');
        $cy = $cy->fresh();
        $this->assertContains($cy->status, ['completed', 'partial']);
        $this->assertSame(2, $cy->attempts);
        $this->assertSame(1, AnalysisRun::count(), 'the failed run was resumed, not duplicated');
    }

    public function test_retries_are_bounded_and_back_off_exponentially(): void
    {
        $state = $this->flakyGsc(99);
        $this->enable(['retry_attempts' => 2]);
        $c = $this->auto();

        $this->tickAt(self::MONDAY);
        $this->assertSame('retry_wait', $this->cycle($c)->fresh()->status);
        $this->dueAt('2026-12-07 10:01');
        $cy = $this->cycle($c)->fresh();
        $this->assertSame('retry_wait', $cy->status);
        $this->assertSame(2, $cy->attempts);
        $this->assertSame('2026-12-07 12:01', $cy->next_attempt_at->setTimezone('Asia/Kolkata')->format('Y-m-d H:i'), 'second wait is twice the first');

        $this->dueAt('2026-12-07 12:02');
        $cy = $this->cycle($c)->fresh();
        $this->assertSame('failed', $cy->status, 'one initial attempt + 2 retries, then it stops');
        $this->assertSame(3, $cy->attempts);
        $calls = $state->calls;
        $this->dueAt('2026-12-08 12:00');
        $this->assertSame($calls, $state->calls, 'no further requests after the bound is reached');
    }

    public function test_retry_switch_off_means_no_automatic_retry(): void
    {
        $this->flakyGsc(99);
        $this->enable(['retry_enabled' => false]);
        $c = $this->auto();
        $this->tickAt(self::MONDAY);
        $cy = $this->cycle($c)->fresh();
        $this->assertSame('failed', $cy->status);
        $this->assertSame(1, $cy->attempts);
        $this->assertNull($cy->next_attempt_at);
    }

    public function test_permanent_credential_failures_are_not_retried_and_manual_retry_is_safe(): void
    {
        $gsc = $this->fakeGsc();
        $this->geminiEchoes();
        $state = (object) ['fail' => true, 'calls' => 0];
        $gsc->beforeQuery = function () use ($state) {
            $state->calls++;
            if ($state->fail) {
                throw new GscException('Google rejected the credentials (401).', 'auth', 401);
            }
        };
        $this->enable();
        $c = $this->auto();
        $this->tickAt(self::MONDAY);
        $cy = $this->cycle($c)->fresh();
        $this->assertSame('failed', $cy->status);
        $this->assertTrue($cy->permanent);
        $calls = $state->calls;
        $this->dueAt('2026-12-08 09:00');
        $this->assertSame($calls, $state->calls, 'no automatic retry of a permanent failure');

        // An administrator fixes the credentials and retries manually: same cycle, same periods, tasks never duplicated.
        $this->assertSame('revoked', $c->gscConnection->fresh()->status, 'Google rejecting the credentials marks the connection revoked');
        $state->fail = false;
        GscConnection::where('client_id', $c->id)->update(['status' => 'connected']);   // the administrator reconnects in Settings
        $user = $this->admin();
        $this->travelTo($this->at('2026-12-08 10:00'));
        $cy = $this->engine()->retryCycle($cy, $user, 20, $this->at('2026-12-08 10:00'));
        $this->assertContains($cy->status, ['completed', 'partial'], json_encode($cy->only(['status', 'reason', 'failure_kind', 'attempts'])));
        $this->assertSame(1, AutomationCycle::count());
        $this->assertSame(1, AnalysisRun::count());
        $tasks = SeoTask::count();
        $this->assertLessThanOrEqual(3, $tasks);
        $this->assertSame(1, ActivityLog::where('event', 'scheduler.manual_retry')->count());
        $this->assertSame($user->id, ActivityLog::where('event', 'scheduler.manual_retry')->first()->user_id);

        // A second dispatch of the same slot afterwards still changes nothing.
        $this->engine()->dispatchSlot($this->at(self::MONDAY), 'cli');
        $this->dueAt('2026-12-08 11:00');
        $this->assertSame($tasks, SeoTask::count());
        $this->assertSame(1, AutomationCycle::count());
    }

    public function test_gemini_not_configured_leaves_a_partial_cycle_with_evidence_and_no_retry_loop(): void
    {
        $this->fakeGsc();
        $this->enable();
        $c = $this->auto();
        $this->tickAt(self::MONDAY);
        $cy = $this->cycle($c)->fresh();
        $run = $cy->analysisRun;
        if ($run->opportunities_count === 0) {
            $this->markTestSkipped('fake data produced no opportunities');
        }
        $this->assertSame('partial', $cy->status);
        $this->assertSame('gemini_not_ready', $cy->failure_kind);
        $this->assertTrue($cy->permanent);
        $this->assertGreaterThan(0, $run->opportunities_count, 'detected opportunities are preserved');
        $this->assertSame(0, SeoTask::count(), 'no task without a validated draft');
        $this->dueAt('2026-12-08 12:00');
        $this->assertSame(1, $cy->fresh()->attempts);
    }

    public function test_transient_gemini_failure_leaves_failed_items_that_a_later_attempt_completes(): void
    {
        $this->fakeGsc();
        $this->readyGemini(['retries' => 0]);
        Http::swap(new Factory);
        Http::fake(['*' => Http::response(['error' => ['code' => 503, 'message' => 'The model is overloaded.', 'status' => 'UNAVAILABLE']], 503)]);
        $this->enable();
        $c = $this->auto();
        $this->tickAt(self::MONDAY);
        $cy = $this->cycle($c)->fresh();
        if ($cy->analysisRun->opportunities_count === 0) {
            $this->markTestSkipped('fake data produced no opportunities');
        }
        $this->assertSame('retry_wait', $cy->status);
        $this->assertSame(0, SeoTask::count());

        $this->geminiEchoes();
        $this->dueAt('2026-12-07 10:05');
        $cy = $cy->fresh();
        $this->assertSame('completed', $cy->status);
        $this->assertGreaterThan(0, SeoTask::count());
        $this->assertLessThanOrEqual(3, SeoTask::count());
        $this->assertSame(1, AnalysisRun::count());
    }

    public function test_interrupted_run_is_released_and_resumed(): void
    {
        $this->fakeGsc();
        $this->geminiEchoes();
        $this->enable();
        $c = $this->auto();
        $this->travelTo($this->at(self::MONDAY));
        $this->engine()->dispatchSlot($this->at(self::MONDAY), 'cli');
        $cy = $this->cycle($c);
        // A process killed mid-run (hosting time limit): a run stuck in "fetching" with an old heartbeat.
        $run = app(AnalysisPipeline::class)->start($c, $cy->periods(), 'web', null, 'scheduled', ['require_final' => true, 'task_cap' => 3]);
        $run->update(['status' => 'running', 'stage' => 'fetching', 'heartbeat_at' => now()->subHours(2)]);
        $cy->update(['status' => 'running', 'analysis_run_id' => $run->id, 'attempts' => 1]);

        $this->dueAt('2026-12-07 11:00');
        $cy = $cy->fresh();
        $this->assertSame('retry_wait', $cy->status, json_encode($cy->only(['status', 'reason', 'failure_kind', 'attempts'])));
        $this->assertSame('interrupted', $cy->failure_kind);
        $this->assertNull($run->fresh()->active_key, 'the stale lock was released');

        $this->dueAt('2026-12-07 12:30');
        $cy = $cy->fresh();
        $this->assertContains($cy->status, ['completed', 'partial'], json_encode($cy->only(['status', 'reason', 'failure_kind', 'attempts', 'next_attempt_at'])));
        $this->assertSame(1, AnalysisRun::count());
    }

    public function test_task_cap_setting_limits_drafts_and_never_exceeds_three(): void
    {
        $this->fakeGsc();
        $this->geminiEchoes();
        $this->enable(['task_cap' => 1]);
        $c = $this->auto();
        $this->tickAt(self::MONDAY);
        $this->assertLessThanOrEqual(1, SeoTask::where('client_id', $c->id)->count());
    }

    // ----------------------------------------------------------------- commands

    public function test_tick_and_weekly_commands_run_for_real(): void
    {
        $this->fakeGsc();
        $this->geminiEchoes();
        $this->enable();
        $c = $this->auto();
        $this->travelTo($this->at(self::MONDAY));

        $this->artisan('seo:tick', ['--source' => 'test', '--no-dispatch' => true])->assertExitCode(0);
        $this->assertSame('test', $this->engine()->settings()->last_tick_source);
        $this->assertSame(0, AutomationCycle::count());

        $this->artisan('seo:weekly-analysis')->expectsOutputToContain('2026-11-27..2026-12-03 vs 2026-11-20..2026-11-26')->assertExitCode(0);
        $this->assertSame(1, AutomationCycle::count());
        $this->artisan('seo:weekly-analysis')->assertExitCode(0);   // repeat: idempotent
        $this->assertSame(1, AutomationCycle::count());
        $this->assertSame(1, AnalysisRun::count());
    }

    public function test_weekly_command_refuses_when_automation_is_off_unless_forced(): void
    {
        $this->fakeGsc();
        $this->auto();
        $this->travelTo($this->at(self::MONDAY));
        $this->artisan('seo:weekly-analysis')->assertExitCode(1);
        $this->assertSame(0, AutomationCycle::count());
        $this->artisan('seo:weekly-analysis', ['--force' => true])->assertExitCode(0);
        $this->assertSame(1, AutomationCycle::count());
    }

    public function test_prune_removes_old_heartbeats_and_old_logs_only(): void
    {
        $log = app(ActivityLogger::class);
        $old = $log->log('scheduler.heartbeat', 'info', 'x');
        $oldOther = $log->log('client.created', 'success', 'x');
        $keepBeat = $log->log('scheduler.heartbeat', 'info', 'x');
        $keepOther = $log->log('client.created', 'success', 'x');
        ActivityLog::where('id', $old->id)->update(['created_at' => now()->subDays(20)]);
        ActivityLog::where('id', $oldOther->id)->update(['created_at' => now()->subDays(20)]);
        $this->artisan('seo:prune-logs')->assertExitCode(0);
        $this->assertNull(ActivityLog::find($old->id));
        $this->assertNotNull(ActivityLog::find($oldOther->id), '20-day-old non-heartbeat rows are within retention');
        $this->assertNotNull(ActivityLog::find($keepBeat->id));
        $this->assertNotNull(ActivityLog::find($keepOther->id));
        ActivityLog::where('id', $oldOther->id)->update(['created_at' => now()->subDays(400)]);
        $this->artisan('seo:prune-logs')->assertExitCode(0);
        $this->assertNull(ActivityLog::find($oldOther->id));
    }

    public function test_scheduler_is_registered_with_the_tick_every_minute(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('seo:tick')->assertExitCode(0);
    }
}
