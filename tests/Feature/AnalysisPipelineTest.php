<?php

namespace Tests\Feature;

use App\Exceptions\AnalysisBusyException;
use App\Exceptions\GscException;
use App\Models\AiRequestLog;
use App\Models\AnalysisRun;
use App\Models\Client;
use App\Models\GscConnection;
use App\Models\GscFetchRun;
use App\Models\SeoOpportunity;
use App\Models\SeoTask;
use App\Models\TaskActivityLog;
use App\Models\TimeTracking;
use App\Models\User;
use App\Services\Analysis\AnalysisPipeline;
use App\Services\Analysis\RuleSet;
use App\Services\Gsc\ComparisonPeriods;
use App\Services\Tasks\TaskFactory;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Steps 21, 22, 26: the shared workflow, task cap, duplicate prevention, failure and retry behaviour. Gemini and Google are test doubles. */
class AnalysisPipelineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // These workflow tests use click-decline fixtures; category detection itself is covered in OpportunityDetectionTest.
        config(['seo.rules.enabled_categories.default' => ['click_decline', 'low_ctr', 'growing_impressions']]);
    }

    private function pipeline(): AnalysisPipeline
    {
        return app(AnalysisPipeline::class);
    }

    /** Four qualifying click declines of decreasing size, plus property totals for both periods. */
    private function declineSnapshot(Client $client, int $count = 4)
    {
        $pages = [];
        foreach (array_slice([['a', 110], ['b', 60], ['c', 40], ['d', 25]], 0, $count) as [$n, $prev]) {
            $pages["https://x.test/{$n}"] = [[10, 500, 5.0], [$prev, 500, 3.0]];
        }

        return $this->snapshot($client, $pages, [], [], ['current' => [200, 5000, 6.0], 'previous' => [400, 5200, 5.0]]);
    }

    private function geminiEchoes(): void
    {
        Http::swap(new Factory); // drop earlier stubs: the first matching stub would otherwise win
        Http::fake(function (Request $r) {
            $facts = json_decode($r->data()['contents'][0]['parts'][0]['text'], true);

            return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode([
                'opportunity_id' => $facts['opportunity']['id'],
                'task_title' => 'Investigate click decline',
                'finding' => 'Clicks declined between the two periods for this URL.',
                'opportunity_explanation' => 'The verified data shows a decline; the cause is not established and needs human investigation.',
                'proposed_actions' => ['Review the top queries for this page in Search Console.', 'Compare the snippet with current search intent.'],
                'verification_method' => 'Compare clicks for this URL in the next weekly period.',
                'data_gap_notes' => '',
            ])]]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 10]], 200);
        });
    }

    private function runAnalysis(Client $client, array $options = ['use_stored' => true], ?User $user = null): AnalysisRun
    {
        $run = $this->pipeline()->start($client, ComparisonPeriods::latestComplete(), 'web', $user, 'manual', $options);

        return $this->pipeline()->runToCompletion($run);
    }

    public function test_zero_qualifying_opportunities_is_a_successful_analysis_without_calling_gemini(): void
    {
        $this->readyGemini();
        Http::fake();
        $client = $this->connectedClient();
        $this->snapshot($client, ['https://x.test/a' => [[10, 300, 4.0], [10, 300, 4.0]]], [], [], ['current' => [10, 300, 4.0], 'previous' => [10, 300, 4.0]]);
        $run = $this->runAnalysis($client);
        $this->assertSame('completed', $run->status);
        $this->assertSame('done', $run->stage);
        $this->assertSame('not_required', $run->ai_status);
        $this->assertSame(0, $run->opportunities_count);
        $this->assertSame(0, SeoTask::count());
        $this->assertNull($run->active_key, 'lock released');
        Http::assertNothingSent();
    }

    public function test_full_run_creates_at_most_three_pending_review_tasks_from_verified_evidence(): void
    {
        $this->readyGemini();
        $this->geminiEchoes();
        $client = $this->connectedClient();
        $fetch = $this->declineSnapshot($client, 4);
        $run = $this->runAnalysis($client);

        $this->assertSame('completed', $run->status);
        $this->assertSame('completed', $run->ai_status);
        $this->assertSame(4, $run->opportunities_count);
        $this->assertSame(3, $run->tasks_generated, 'four qualify, never more than three tasks');
        $this->assertSame($fetch->id, $run->gsc_fetch_run_id);
        $this->assertSame(3, SeoTask::count());

        $tasks = SeoTask::with('opportunity')->orderBy('id')->get();
        foreach ($tasks as $t) {
            $this->assertSame('pending', $t->review_status);
            $this->assertSame('not_started', $t->execution_status);
            $this->assertNull($t->assigned_to);
            $this->assertMatchesRegularExpression('/^TSK-\d{5}$/', $t->task_uid);
            $this->assertSame($t->opportunity->priority, $t->priority, 'priority comes from the application, not Gemini');
            $this->assertEquals($t->opportunity->current_metrics['clicks'], $t->metrics['current']['clicks'], 'metrics copied from verified source');
            $this->assertEquals($t->opportunity->changes['clicks_abs'], $t->metrics['changes']['clicks_abs']);
            $this->assertSame($t->opportunity->entity, $t->url);
            $this->assertSame($t->title, $t->original_ai_content['task_title']);
            $this->assertNotNull($t->generated_at);
            $this->assertSame($t->open_key, $t->canonical_key);
            $this->assertSame('2026', $t->current_start->format('Y'));
        }
        // Highest-ranked three were selected: a (-100), b (-50), c (-30); d is kept as a finding but not generated.
        $this->assertSame(['https://x.test/a', 'https://x.test/b', 'https://x.test/c'], $tasks->pluck('url')->all());
        $d = SeoOpportunity::where('entity', 'https://x.test/d')->first();
        $this->assertSame('skipped', $d->status);
        $this->assertStringContainsString('limit of 3', $d->skip_reason);
        $this->assertSame(4, SeoOpportunity::count(), 'every detected finding stays available');

        $this->assertSame(3, AiRequestLog::where('status', 'success')->count());
        $this->assertSame(3, TaskActivityLog::where('event', 'created')->count());
        $tt = TimeTracking::where('analysis_run_id', $run->id)->first();
        $this->assertSame(3, $tt->tasks_generated);
        $this->assertSame(4, $tt->opportunities_detected);
        $this->assertNotNull($tt->server_execution_seconds);
    }

    public function test_stages_are_recorded_for_real_in_order(): void
    {
        $this->readyGemini();
        $this->geminiEchoes();
        $client = $this->connectedClient();
        $this->declineSnapshot($client, 1);
        $run = $this->pipeline()->start($client, ComparisonPeriods::latestComplete(), 'web', null, 'manual', ['use_stored' => true]);
        $this->assertSame('queued', $run->stage);
        $seen = [];
        for ($i = 0; $i < 20 && ! $this->pipeline()->isTerminal($run); $i++) {
            $run = $this->pipeline()->advance($run);
            $seen[] = $run->stage;
        }
        $this->assertSame(['fetching', 'validating', 'comparing', 'detecting', 'generating', 'done'], array_values(array_unique($seen)));
        $stages = $run->summary['stages'];
        foreach (['fetching', 'validating', 'comparing', 'detecting', 'generating'] as $s) {
            $this->assertSame('done', $stages[$s]['status'], $s);
            $this->assertNotNull($stages[$s]['finished_at']);
        }
        $this->assertEqualsWithDelta(-50.0, $run->summary['totals']['changes']['clicks_pct'], 1e-9, 'property totals compared (200 vs 400)');
    }

    public function test_task_limit_rule_is_respected_and_hard_cap_cannot_be_exceeded(): void
    {
        $this->readyGemini();
        $this->geminiEchoes();
        $client = $this->connectedClient();
        app(RuleSet::class)->save((string) $client->id, ['task_limit' => 1], null);
        $this->declineSnapshot($client, 4);
        $this->assertSame(1, $this->runAnalysis($client)->tasks_generated);

        // Tamper with a snapshot to ask for 10: the hard cap of 3 still applies.
        $c2 = $this->connectedClient();
        $this->declineSnapshot($c2, 4);
        $r = $this->pipeline()->start($c2, ComparisonPeriods::latestComplete(), 'web', null, 'manual', ['use_stored' => true]);
        $snap = $r->rules_snapshot;
        $snap['effective']['task_limit'] = 10;
        $r->update(['rules_snapshot' => $snap]);
        $this->assertSame(3, $this->pipeline()->runToCompletion($r)->tasks_generated);
    }

    public function test_rules_are_snapshotted_at_start_and_later_edits_do_not_change_a_running_analysis(): void
    {
        $this->readyGemini();
        $this->geminiEchoes();
        $client = $this->connectedClient();
        $this->declineSnapshot($client, 4);
        $run = $this->pipeline()->start($client, ComparisonPeriods::latestComplete(), 'web', null, 'manual', ['use_stored' => true]);
        app(RuleSet::class)->save('global', ['decline_pct' => 99.0], null); // would detect nothing
        $run = $this->pipeline()->runToCompletion($run);
        $this->assertSame(4, $run->opportunities_count);
        $this->assertEquals(20, $run->rules_snapshot['effective']['decline_pct']);
        $this->assertSame('default', $run->rules_snapshot['sources']['decline_pct']);
    }

    public function test_gemini_not_ready_keeps_evidence_and_leaves_generation_pending_then_retry_completes(): void
    {
        Http::fake();
        $client = $this->connectedClient();
        $this->declineSnapshot($client, 2);
        $run = $this->runAnalysis($client); // no key configured
        $this->assertSame('partial', $run->status);
        $this->assertSame('not_ready', $run->ai_status);
        $this->assertSame(2, $run->opportunities_count);
        $this->assertSame(0, SeoTask::count());
        $this->assertSame(2, SeoOpportunity::where('generation_status', 'pending')->count());
        $this->assertStringContainsString('API key', $run->error_summary);
        Http::assertNothingSent();

        $this->readyGemini();
        $this->geminiEchoes();
        $run = $this->pipeline()->runToCompletion($this->pipeline()->retry($run));
        $this->assertSame('completed', $run->status, (string) $run->error_summary);
        $this->assertSame(2, SeoTask::count());
        $this->assertSame(1, $run->retry_count);
    }

    public function test_a_transient_failure_on_one_opportunity_does_not_block_the_others_and_retry_finishes_it(): void
    {
        $this->readyGemini(['retries' => 0]);
        $client = $this->connectedClient();
        $this->declineSnapshot($client, 3);
        $calls = 0;
        Http::fake(function (Request $r) use (&$calls) {
            $calls++;
            if ($calls === 2) {
                throw new ConnectionException('timed out');
            }
            $facts = json_decode($r->data()['contents'][0]['parts'][0]['text'], true);

            return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode(['opportunity_id' => $facts['opportunity']['id'], 'task_title' => 'T', 'finding' => 'Declined.', 'opportunity_explanation' => 'Unknown cause.', 'proposed_actions' => ['Check queries.'], 'verification_method' => 'Recheck next week.', 'data_gap_notes' => ''])]]], 'finishReason' => 'STOP']]], 200);
        });
        $run = $this->runAnalysis($client);
        $this->assertSame('partial', $run->status);
        $this->assertSame(2, SeoTask::count());
        $failed = SeoOpportunity::where('generation_status', 'failed')->first();
        $this->assertNotNull($failed);
        $this->assertSame(1, $failed->generation_attempts);
        $this->assertSame(1, $run->summary['outcome']['failed']);

        $run = $this->pipeline()->runToCompletion($this->pipeline()->retry($run));
        $this->assertSame('completed', $run->status);
        $this->assertSame(3, SeoTask::count());
        $this->assertSame(2, $failed->fresh()->generation_attempts);
    }

    public function test_auth_failure_stops_further_calls_and_keeps_remaining_work_pending(): void
    {
        $this->readyGemini(['retries' => 0]);
        $client = $this->connectedClient();
        $this->declineSnapshot($client, 3);
        Http::fake(['*' => Http::response(['error' => ['message' => 'API key not valid']], 400)]);
        $run = $this->runAnalysis($client);
        Http::assertSentCount(1);
        $this->assertSame('partial', $run->status);
        $this->assertSame('failed', $run->ai_status);
        $this->assertSame(1, SeoOpportunity::where('generation_status', 'failed')->count());
        $this->assertSame(2, SeoOpportunity::where('generation_status', 'pending')->count());
        $this->assertSame(3, $run->opportunities_count);
    }

    public function test_retry_attempts_are_bounded(): void
    {
        $this->readyGemini(['retries' => 0]);
        $client = $this->connectedClient();
        $this->declineSnapshot($client, 1);
        Http::fake(['*' => Http::response(['error' => ['message' => 'busy']], 503)]);
        $run = $this->runAnalysis($client);
        for ($i = 0; $i < 2; $i++) {
            $run = $this->pipeline()->runToCompletion($this->pipeline()->retry($run));
        }
        $this->assertSame(3, SeoOpportunity::first()->generation_attempts);
        $this->expectException(\InvalidArgumentException::class);
        $this->pipeline()->retry($run); // all attempts used
    }

    public function test_repeated_run_over_the_same_dates_does_not_duplicate_tasks_and_attaches_evidence(): void
    {
        $this->readyGemini();
        $this->geminiEchoes();
        $client = $this->connectedClient();
        $this->declineSnapshot($client, 3);
        $first = $this->runAnalysis($client);
        $this->assertSame(3, $first->tasks_generated);

        $second = $this->runAnalysis($client);
        $this->assertSame('completed', $second->status);
        $this->assertSame(3, $second->opportunities_count, 'findings are still recorded');
        $this->assertSame(0, $second->tasks_generated);
        $this->assertSame(3, $second->duplicates_skipped);
        $this->assertSame(3, SeoTask::count());
        $this->assertSame(3, SeoOpportunity::where('analysis_run_id', $second->id)->where('status', 'covered')->count());
        $this->assertSame(3, TaskActivityLog::where('event', 'evidence_added')->count());
        Http::assertSentCount(3); // no new Gemini calls
    }

    public function test_a_rejected_or_completed_task_frees_the_issue_for_a_new_task(): void
    {
        $this->readyGemini();
        $this->geminiEchoes();
        $client = $this->connectedClient();
        $this->declineSnapshot($client, 1);
        $this->runAnalysis($client);
        SeoTask::first()->update(['review_status' => 'rejected', 'open_key' => null]);
        $again = $this->runAnalysis($client);
        $this->assertSame(1, $again->tasks_generated);
        $this->assertSame(2, SeoTask::count());
    }

    public function test_same_url_in_two_clients_is_never_merged(): void
    {
        $this->readyGemini();
        $this->geminiEchoes();
        $a = $this->connectedClient();
        $b = $this->connectedClient();
        $this->declineSnapshot($a, 1);
        $this->declineSnapshot($b, 1);
        $this->runAnalysis($a);
        $this->runAnalysis($b);
        $this->assertSame(2, SeoTask::count());
        $this->assertSame([$a->id, $b->id], SeoTask::orderBy('id')->pluck('client_id')->all());
    }

    public function test_database_unique_key_blocks_a_racing_duplicate_even_if_the_pre_check_missed_it(): void
    {
        $this->readyGemini();
        $client = $this->connectedClient();
        $opp = $this->makeOpportunity($client);
        $factory = app(TaskFactory::class);
        $content = ['task_title' => 'T', 'finding' => 'F', 'opportunity_explanation' => 'E', 'proposed_actions' => ['A'], 'verification_method' => 'V', 'data_gap_notes' => ''];
        $a = $factory->createFromOpportunity($opp, $content);
        $this->assertTrue($a['created']);
        // Simulate the race: a second worker whose pre-check saw nothing tries to insert the same open task.
        $this->assertSame(1, SeoTask::where('open_key', $opp->dedupe_key)->count());
        $this->expectException(QueryException::class);
        SeoTask::create(['task_uid' => 'TSK-DUP', 'client_id' => $client->id, 'title' => 'x', 'type' => 'click_decline', 'priority' => 'high', 'canonical_key' => $opp->dedupe_key, 'open_key' => $opp->dedupe_key]);
    }

    public function test_second_task_for_the_same_opportunity_returns_the_existing_task(): void
    {
        $client = $this->connectedClient();
        $opp = $this->makeOpportunity($client);
        $factory = app(TaskFactory::class);
        $content = ['task_title' => 'T', 'finding' => 'F', 'opportunity_explanation' => 'E', 'proposed_actions' => ['A'], 'verification_method' => 'V', 'data_gap_notes' => ''];
        $first = $factory->createFromOpportunity($opp, $content);
        $second = $factory->createFromOpportunity($opp, $content);
        $this->assertTrue($first['created']);
        $this->assertFalse($second['created']);
        $this->assertSame($first['task']->id, $second['task']->id);
        $this->assertSame(1, SeoTask::count());
    }

    public function test_only_one_active_analysis_per_client_and_lock_is_released_on_completion(): void
    {
        $client = $this->connectedClient();
        $this->declineSnapshot($client, 1);
        $first = $this->pipeline()->start($client, ComparisonPeriods::latestComplete(), 'web', null, 'manual', ['use_stored' => true]);
        try {
            $this->pipeline()->start($client, ComparisonPeriods::latestComplete(), 'web', null, 'manual', ['use_stored' => true]);
            $this->fail('second concurrent start must be refused');
        } catch (AnalysisBusyException $e) {
            $this->assertSame($first->id, $e->run->id);
        }
        $this->assertSame(1, AnalysisRun::count());

        // another client is unaffected
        $other = $this->connectedClient();
        $this->assertNotNull($this->pipeline()->start($other, ComparisonPeriods::latestComplete(), 'web', null, 'manual', ['use_stored' => true]));

        $this->readyGemini();
        Http::fake();
        $this->pipeline()->runToCompletion($first);
        $this->assertNotNull($this->pipeline()->start($client, ComparisonPeriods::latestComplete(), 'web', null, 'manual', ['use_stored' => true]));
    }

    public function test_stale_active_run_is_released_so_the_client_is_not_locked_forever(): void
    {
        $client = $this->connectedClient();
        $old = $this->pipeline()->start($client, ComparisonPeriods::latestComplete(), 'web', null, 'manual', ['use_stored' => true]);
        $old->update(['heartbeat_at' => now()->subMinutes(45)]);
        $new = $this->pipeline()->start($client, ComparisonPeriods::latestComplete(), 'web', null, 'manual', ['use_stored' => true]);
        $this->assertNotSame($old->id, $new->id);
        $this->assertSame('failed', $old->fresh()->status);
        $this->assertStringContainsString('stopped responding', $old->fresh()->error_summary);
        $this->assertNull($old->fresh()->active_key);
    }

    public function test_concurrent_advance_calls_do_not_double_execute_a_stage(): void
    {
        $client = $this->connectedClient();
        $this->declineSnapshot($client, 1);
        $run = $this->pipeline()->start($client, ComparisonPeriods::latestComplete(), 'web', null, 'manual', ['use_stored' => true]);
        $held = Cache::lock('analysis-run-'.$run->id, 60);
        $this->assertTrue($held->get());
        $after = $this->pipeline()->advance($run);
        $this->assertSame('queued', $after->stage, 'a second worker returns the current state without running');
        $held->release();
        $this->assertSame('fetching', $this->pipeline()->advance($run)->stage);
    }

    public function test_invalid_input_is_refused_before_anything_is_created(): void
    {
        $client = $this->connectedClient();
        $bad = new ComparisonPeriods('2026-11-23', '2026-11-29', '2026-11-20', '2026-11-26');
        try {
            $this->pipeline()->start($client, $bad);
            $this->fail('overlapping periods must be refused');
        } catch (\InvalidArgumentException) {
        }
        $inactive = $this->client(['status' => 'inactive']);
        try {
            $this->pipeline()->start($inactive, ComparisonPeriods::latestComplete());
            $this->fail('inactive client must be refused');
        } catch (\InvalidArgumentException) {
        }
        $this->assertSame(0, AnalysisRun::count());
    }

    public function test_google_failure_fails_the_run_at_fetching_without_stale_data_and_can_be_retried(): void
    {
        $this->readyGemini();
        $this->geminiEchoes();
        $fake = $this->fakeGsc();
        $fake->beforeQuery = fn () => throw new GscException('Google rejected the credentials (401).', 'auth', 401);
        $client = $this->connectedClient();
        $run = $this->runAnalysis($client, []);
        $this->assertSame('failed', $run->status);
        $this->assertSame('failed', $run->gsc_status);
        $this->assertSame('fetching', $run->summary['failed_stage']);
        $this->assertStringContainsString('rejected the credentials', $run->error_summary);
        $this->assertNull($run->active_key);
        $this->assertSame(0, SeoOpportunity::count());

        $fake->beforeQuery = null;
        GscConnection::where('client_id', $client->id)->update(['status' => 'connected']);
        $retried = $this->pipeline()->runToCompletion($this->pipeline()->retry($run));
        $this->assertContains($retried->status, ['completed', 'partial'], (string) $retried->error_summary);
        $this->assertSame('completed', $retried->gsc_status);
        $this->assertNotNull($retried->gsc_fetch_run_id);
    }

    public function test_full_workflow_with_fake_google_collects_then_analyses(): void
    {
        $this->readyGemini();
        $this->geminiEchoes();
        $this->fakeGsc();
        $client = $this->connectedClient();
        $run = $this->runAnalysis($client, []);
        $this->assertContains($run->status, ['completed', 'partial']);
        $this->assertNotNull($run->gsc_fetch_run_id);
        $this->assertSame($run->id, GscFetchRun::find($run->gsc_fetch_run_id)->analysis_run_id);
        $this->assertLessThanOrEqual(3, SeoTask::count());
        $this->assertSame($run->opportunities_count, SeoOpportunity::where('analysis_run_id', $run->id)->count());
    }

    public function test_use_stored_without_a_snapshot_fails_with_a_clear_message(): void
    {
        $run = $this->runAnalysis($this->connectedClient());
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('No stored Search Console snapshot', $run->error_summary);
    }

    public function test_missing_property_totals_fail_validation_instead_of_comparing_blindly(): void
    {
        $client = $this->connectedClient();
        $this->snapshot($client, ['https://x.test/a' => [[1, 100, 3.0], [9, 100, 3.0]]]); // no totals
        $run = $this->runAnalysis($client);
        $this->assertSame('failed', $run->status);
        $this->assertSame('validating', $run->summary['failed_stage']);
        $this->assertStringContainsString('Property-level totals are missing', $run->error_summary);
    }

    public function test_incomplete_source_data_is_flagged_and_lowers_priority_scores(): void
    {
        $this->readyGemini();
        Http::fake();
        $client = $this->connectedClient();
        $this->snapshot($client, ['https://x.test/a' => [[10, 500, 5.0], [110, 500, 3.0]]], [], [], ['current' => [10, 500, 5.0], 'previous' => [110, 500, 3.0]], false);
        $run = $this->runAnalysis($client);
        $types = array_column($run->data_gaps, 'type');
        $this->assertContains('incomplete_period', $types);
        $this->assertSame(0.8, SeoOpportunity::first()->evidence['priority_components']['reliability']);
    }

    public function test_artisan_command_runs_the_same_pipeline(): void
    {
        $this->readyGemini();
        $this->geminiEchoes();
        $client = $this->connectedClient();
        $this->declineSnapshot($client, 2);
        $this->artisan('analysis:run', ['client' => $client->id, '--stored' => true])->assertExitCode(0);
        $this->assertSame(2, SeoTask::count());
        $this->assertSame('cli', AnalysisRun::first()->options['source'] ?? 'cli');
    }
}
