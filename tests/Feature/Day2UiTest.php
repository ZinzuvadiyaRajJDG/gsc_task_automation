<?php

namespace Tests\Feature;

use App\Models\AnalysisRun;
use App\Models\Client;
use App\Models\SeoRuleChange;
use App\Models\SeoTask;
use App\Models\TimeTracking;
use App\Models\User;
use App\Services\Analysis\RuleSet;
use App\Services\Gsc\ComparisonPeriods;
use App\Services\Reports\TimeSavings;
use App\Services\Tasks\TaskFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Day 2 pages and workflows (Steps 15, 17, 23-29). Google and Gemini are test doubles; this is not live verification. */
class Day2UiTest extends TestCase
{
    use RefreshDatabase;

    private function content(int $oppId = 1): array
    {
        return ['opportunity_id' => $oppId, 'task_title' => 'Investigate click decline', 'finding' => 'Clicks fell from 100 to 60.', 'opportunity_explanation' => 'Cause not established.', 'proposed_actions' => ['Review top queries.', 'Check the snippet.'], 'verification_method' => 'Compare next week.', 'data_gap_notes' => ''];
    }

    private function task(?Client $client = null, array $over = []): SeoTask
    {
        $o = $this->makeOpportunity($client, $over);

        return app(TaskFactory::class)->createFromOpportunity($o, $this->content($o->id))['task'];
    }

    private function assignTo(User $u, Client $c): void
    {
        $u->clients()->attach($c->id);
    }

    private function ruleForm(array $over = [], string $scope = 'global'): array
    {
        $eff = app(RuleSet::class)->effective();
        $eff['critical_urls'] = '';

        return ['scope' => $scope, 'rules' => $over + $eff];
    }

    // ------------------------------------------------------------------ SEO rules page

    public function test_rules_page_is_admin_only(): void
    {
        $this->actingAs($this->member())->get('/settings/seo-rules')->assertForbidden();
        $this->actingAs($this->member())->put('/settings/seo-rules', ['rules' => []])->assertForbidden();
        $this->actingAs($this->admin())->get('/settings/seo-rules')->assertOk()->assertSee('Minimum previous clicks')->assertSee('Built-in default');
    }

    public function test_admin_can_save_validate_and_restore_global_rules_with_history(): void
    {
        $this->actingAs($this->admin());

        $this->put('/settings/seo-rules', $this->ruleForm(['task_limit' => 9]))->assertSessionHasErrors('task_limit');
        $this->assertSame(0, SeoRuleChange::count());

        $this->put('/settings/seo-rules', $this->ruleForm(['decline_pct' => 35]))->assertRedirect('/settings/seo-rules')->assertSessionHas('status');
        $this->assertSame(35.0, (float) app(RuleSet::class)->effective()['decline_pct']);
        $this->assertSame(1, SeoRuleChange::where('rule_key', 'decline_pct')->count());
        $this->get('/settings/seo-rules')->assertOk()->assertSee('Set globally');

        $this->delete('/settings/seo-rules', ['scope' => 'global'])->assertRedirect();
        $this->assertSame(20.0, (float) app(RuleSet::class)->effective()['decline_pct']);
    }

    public function test_client_override_stores_only_differences_and_does_not_change_global(): void
    {
        $this->actingAs($this->admin());
        $c = $this->client();
        $rules = app(RuleSet::class);
        $this->put('/settings/seo-rules', $this->ruleForm(['decline_pct' => 50], (string) $c->id))->assertSessionHasNoErrors();
        $this->assertSame(50.0, (float) $rules->effective($c)['decline_pct']);
        $this->assertSame(20.0, (float) $rules->effective()['decline_pct']);
        $this->assertSame(['decline_pct'], array_keys($rules->stored((string) $c->id)));
        $this->get('/settings/seo-rules?scope='.$c->id)->assertOk()->assertSee('Client override');
    }

    // ------------------------------------------------------------------ Opportunities

    public function test_opportunities_list_filters_and_isolates_clients(): void
    {
        $mine = $this->client(['name' => 'Mine Co']);
        $other = $this->client(['name' => 'Other Co']);
        $member = $this->member();
        $this->assignTo($member, $mine);
        $a = $this->makeOpportunity($mine, ['entity' => 'https://mine.test/alpha', 'dedupe_key' => sha1('a')]);
        $this->makeOpportunity($mine, ['entity' => 'https://mine.test/beta', 'priority' => 'low', 'type' => 'low_ctr', 'dedupe_key' => sha1('b')]);
        $secret = $this->makeOpportunity($other, ['entity' => 'https://other.test/secret', 'dedupe_key' => sha1('c')]);

        $this->actingAs($member);
        $this->get('/opportunities')->assertOk()->assertSee('alpha')->assertSee('beta')->assertDontSee('other.test/secret');
        $this->get('/opportunities?priority=low')->assertSee('beta')->assertDontSee('mine.test/alpha');
        $this->get('/opportunities?type=click_decline')->assertSee('alpha')->assertDontSee('mine.test/beta');
        $this->get('/opportunities?search=alp')->assertSee('alpha')->assertDontSee('mine.test/beta');
        $this->get('/opportunities?search=%25')->assertOk()->assertDontSee('mine.test/alpha'); // wildcard is literal
        $this->get('/opportunities?client='.$other->id)->assertOk()->assertDontSee('other.test/secret'); // cannot widen scope
        $this->get('/opportunities?sort=clicks&dir=asc')->assertOk();
        $this->get('/opportunities?type=bogus')->assertSessionHasErrors('type');
        $this->get("/opportunities/{$a->id}")->assertOk()->assertSee('Priority reasoning')->assertSee('Generate task draft');
        $this->get("/opportunities/{$secret->id}")->assertForbidden();
    }

    public function test_opportunities_empty_state_and_escaping(): void
    {
        $this->actingAs($this->admin());
        $this->get('/opportunities')->assertOk()->assertSee('No opportunities yet');
        $o = $this->makeOpportunity(null, ['entity' => '<script>alert(1)</script>', 'detection_reason' => '<img src=x onerror=alert(1)>']);
        $this->get('/opportunities')->assertDontSee('<script>alert(1)</script>', false);
        $this->get("/opportunities/{$o->id}")->assertDontSee('<img src=x', false)->assertSee('&lt;img src=x', false);
    }

    public function test_manual_generation_creates_a_pending_task_and_reports_not_ready_honestly(): void
    {
        $this->actingAs($this->admin());
        $o = $this->makeOpportunity();
        $o->analysisRun()->update(['status' => 'completed', 'stage' => 'done']);
        $this->post("/opportunities/{$o->id}/generate")->assertRedirect()->assertSessionHas('error');
        $this->assertSame(0, SeoTask::count());

        $this->readyGemini();
        Http::swap(new Factory);
        Http::fake(fn (Request $r) => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($this->content($o->id))]]], 'finishReason' => 'STOP']], 'usageMetadata' => []], 200));
        $this->post("/opportunities/{$o->id}/generate")->assertRedirect()->assertSessionHas('status');
        $t = SeoTask::first();
        $this->assertSame('pending', $t->review_status);
        $this->assertSame('not_started', $t->execution_status);
        $this->get("/opportunities/{$o->id}")->assertSee($t->task_uid);
    }

    // ------------------------------------------------------------------ Analysis / Run Now

    public function test_run_now_advances_real_stages_to_completion_and_blocks_duplicates(): void
    {
        config(['seo.rules.enabled_categories.default' => ['click_decline']]); // the fixture below is a click decline
        $this->actingAs($this->admin());
        $c = $this->connectedClient();
        $this->snapshot($c, ['https://x.test/a' => [[10, 500, 5.0], [100, 500, 3.0]]], [], [], ['current' => [10, 500, 5.0], 'previous' => [100, 500, 3.0]]);
        $this->get('/analysis/create')->assertOk()->assertSee('Run analysis');

        $p = ComparisonPeriods::latestComplete()->toArray() + ['client_id' => $c->id, 'search_type' => 'web', 'use_stored' => '1'];
        $res = $this->post('/analysis', $p);
        $run = AnalysisRun::first();
        $res->assertRedirect("/analysis/{$run->id}");
        $this->assertSame('queued', $run->status);

        $this->post('/analysis', $p)->assertRedirect("/analysis/{$run->id}")->assertSessionHas('warning');
        $this->assertSame(1, AnalysisRun::count());

        $this->get("/analysis/{$run->id}")->assertOk()->assertSee('Fetching Search Console data')->assertSee('Waiting');
        $j = [];
        for ($i = 0; $i < 12; $i++) {
            $j = $this->postJson("/analysis/{$run->id}/advance")->assertOk()->json();
            if ($j['terminal']) {
                break;
            }
        }
        $this->assertTrue($j['terminal']);
        $this->assertSame(1, $j['opportunities']);
        $this->assertContains($j['status'], ['completed', 'partial']);
        $this->assertSame(['done', 'done', 'done', 'done'], array_column(array_slice($j['stages'], 0, 4), 'status'));
        $this->assertNull($run->fresh()->active_key);

        $this->get("/analysis/{$run->id}")->assertOk()->assertSee('Rules used')->assertSee('Property totals');
        $this->get('/analysis')->assertOk()->assertSee("#{$run->id}");
    }

    public function test_run_now_rejects_bad_dates_and_other_users_clients_and_shows_failures(): void
    {
        $c = $this->connectedClient();
        $p = ComparisonPeriods::latestComplete()->toArray() + ['client_id' => $c->id, 'search_type' => 'web'];
        $this->actingAs($this->member())->post('/analysis', $p)->assertForbidden();

        $this->actingAs($this->admin());
        $this->post('/analysis', ['current_end' => '2020-01-01'] + $p)->assertSessionHasErrors();
        $this->post('/analysis', $p + ['use_stored' => '1'])->assertRedirect(); // no stored data: the run fails visibly at stage 1
        $run = AnalysisRun::first();
        $this->postJson("/analysis/{$run->id}/advance")->assertOk();
        $j = $this->postJson("/analysis/{$run->id}/advance")->json();
        $this->assertSame('failed', $j['status']);
        $this->assertStringContainsString('No stored Search Console snapshot', $j['error']);
        $this->assertSame('failed', $j['stages'][0]['status']);
        $this->get("/analysis/{$run->id}")->assertSee('Retry failed stage');
    }

    public function test_analysis_pages_are_isolated_by_client(): void
    {
        $mine = $this->client();
        $other = $this->client();
        $member = $this->member();
        $this->assignTo($member, $mine);
        $mk = fn ($c) => AnalysisRun::create(['client_id' => $c->id, 'current_start' => '2026-11-23', 'current_end' => '2026-11-29', 'previous_start' => '2026-11-16', 'previous_end' => '2026-11-22', 'status' => 'completed', 'stage' => 'done']);
        $r1 = $mk($mine);
        $r2 = $mk($other);
        $this->actingAs($member);
        $this->get('/analysis')->assertOk()->assertSee("#{$r1->id}", false);
        $this->get("/analysis/{$r1->id}")->assertOk();
        $this->get("/analysis/{$r2->id}")->assertForbidden();
        $this->postJson("/analysis/{$r2->id}/advance")->assertForbidden();
        $this->assertStringNotContainsString($other->name, $this->get('/analysis')->getContent());
    }

    // ------------------------------------------------------------------ Tasks and review workflow

    public function test_task_list_and_detail_render_with_summary_and_isolation(): void
    {
        $mine = $this->client();
        $other = $this->client();
        $member = $this->member();
        $this->assignTo($member, $mine);
        $t = $this->task($mine);
        $x = $this->task($other, ['entity' => 'https://other.test/p', 'dedupe_key' => sha1('other')]);

        $this->actingAs($member);
        $this->get('/tasks')->assertOk()->assertSee($t->task_uid)->assertDontSee($x->task_uid)->assertSee('Pending review');
        $this->get('/tasks?state=pending')->assertSee($t->task_uid);
        $this->get('/tasks?state=rejected')->assertDontSee($t->task_uid);
        $this->get('/tasks?search=Investigate')->assertSee($t->task_uid);
        $this->get("/tasks/{$t->id}")->assertOk()->assertSee('Accept task')->assertSee('Evidence')->assertSee('Copy details');
        $this->get("/tasks/{$x->id}")->assertForbidden();
        $this->post("/tasks/{$x->id}/transition", ['action' => 'accept'])->assertForbidden();
    }

    public function test_accept_then_execute_and_completion_releases_the_open_key(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);
        $t = $this->task();
        $this->assertNotNull($t->open_key);

        $this->post("/tasks/{$t->id}/transition", ['action' => 'complete'])->assertSessionHas('error'); // cannot skip states
        $this->post("/tasks/{$t->id}/transition", ['action' => 'accept'])->assertSessionHas('status');
        $t->refresh();
        $this->assertSame(['accepted', 'approved', $admin->id], [$t->review_status, $t->execution_status, $t->approved_by]);
        $this->post("/tasks/{$t->id}/transition", ['action' => 'accept'])->assertSessionHas('error'); // double click
        $this->post("/tasks/{$t->id}/transition", ['action' => 'start'])->assertSessionHas('status');
        $this->post("/tasks/{$t->id}/transition", ['action' => 'complete'])->assertSessionHas('status');
        $t->refresh();
        $this->assertSame('completed', $t->execution_status);
        $this->assertNull($t->open_key);
        $this->assertNotNull($t->completed_at);
        $this->assertGreaterThanOrEqual(4, $t->activity()->count());
        $this->get("/tasks/{$t->id}")->assertOk()->assertDontSee('Accept task');
    }

    public function test_edit_preserves_original_ai_content_and_requires_explicit_approval(): void
    {
        $this->actingAs($this->admin());
        $t = $this->task();
        $orig = $t->original_ai_content;
        $edit = ['title' => 'Edited title', 'finding' => 'Edited finding', 'explanation' => 'Edited why', 'proposed_actions' => "1. First step\n- Second step", 'verification_method' => 'Edited verify'];

        $this->put("/tasks/{$t->id}", $edit + ['comment' => 'Tightened'])->assertSessionHas('status');
        $t->refresh();
        $this->assertSame('edited', $t->review_status);
        $this->assertSame('not_started', $t->execution_status, 'editing is not approval');
        $this->assertSame(['First step', 'Second step'], $t->proposed_actions);
        $this->assertSame($orig, $t->original_ai_content);
        $review = $t->reviews()->first();
        $this->assertSame('Investigate click decline', $review->original_content['title']);
        $this->assertSame('Edited title', $review->modified_content['title']);

        $this->put("/tasks/{$t->id}", array_merge($edit, ['proposed_actions' => "First step\nSecond step"]))->assertSessionHas('error'); // unchanged
        $this->post("/tasks/{$t->id}/transition", ['action' => 'start'])->assertSessionHas('error');
        $this->post("/tasks/{$t->id}/transition", ['action' => 'approve'])->assertSessionHas('status');
        $t->refresh();
        $this->assertSame(['edited', 'approved'], [$t->review_status, $t->execution_status]);
        $this->put("/tasks/{$t->id}", ['title' => 'Late', 'finding' => 'x', 'explanation' => 'x', 'proposed_actions' => 'x', 'verification_method' => 'x'])->assertSessionHas('error'); // locked once approved
        $this->get("/tasks/{$t->id}")->assertSee('Original AI draft');
    }

    public function test_edit_validation_and_markup_is_escaped(): void
    {
        $this->actingAs($this->admin());
        $t = $this->task();
        $this->put("/tasks/{$t->id}", ['title' => '', 'finding' => 'f', 'explanation' => 'e', 'proposed_actions' => 'a', 'verification_method' => 'v'])->assertSessionHasErrors('title');
        $this->put("/tasks/{$t->id}", ['title' => 'T', 'finding' => 'f', 'explanation' => 'e', 'proposed_actions' => implode("\n", range(1, 9)), 'verification_method' => 'v'])->assertSessionHasErrors('proposed_actions');
        $this->put("/tasks/{$t->id}", ['title' => '<script>alert(1)</script>', 'finding' => 'f', 'explanation' => 'e', 'proposed_actions' => '<b>x</b>', 'verification_method' => 'v']);
        $this->post("/tasks/{$t->id}/transition", ['action' => 'approve']);
        $this->get("/tasks/{$t->id}")->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;', false);
    }

    public function test_reject_requires_a_reason_frees_the_issue_and_only_admin_reopens(): void
    {
        $admin = $this->admin();
        $member = $this->member();
        $c = $this->client();
        $this->assignTo($member, $c);
        $t = $this->task($c);
        $key = $t->open_key;

        $this->actingAs($member);
        $this->post("/tasks/{$t->id}/transition", ['action' => 'reject'])->assertSessionHas('error');
        $this->post("/tasks/{$t->id}/transition", ['action' => 'reject', 'comment' => 'Not relevant'])->assertSessionHas('status');
        $t->refresh();
        $this->assertSame('rejected', $t->review_status);
        $this->assertNull($t->open_key);
        $this->assertSame('Not relevant', $t->reviews()->first()->comments);
        $this->post("/tasks/{$t->id}/transition", ['action' => 'reopen'])->assertForbidden();
        $this->post("/tasks/{$t->id}/transition", ['action' => 'accept'])->assertSessionHas('error');

        // The same issue can be drafted again after rejection; the old task then cannot be reopened beside it.
        $o2 = $this->makeOpportunity($c, ['dedupe_key' => $key]);
        $t2 = app(TaskFactory::class)->createFromOpportunity($o2, $this->content($o2->id));
        $this->assertTrue($t2['created']);
        $this->actingAs($admin)->post("/tasks/{$t->id}/transition", ['action' => 'reopen'])->assertSessionHas('error');
        SeoTask::whereKey($t2['task']->id)->update(['open_key' => null, 'review_status' => 'rejected']);
        $this->post("/tasks/{$t->id}/transition", ['action' => 'reopen'])->assertSessionHas('status');
        $this->assertSame('pending', $t->fresh()->review_status);
        $this->assertSame($key, $t->fresh()->open_key);
    }

    public function test_request_changes_records_the_comment_without_approving(): void
    {
        $this->actingAs($this->admin());
        $t = $this->task();
        $this->post("/tasks/{$t->id}/transition", ['action' => 'request_edits'])->assertSessionHas('error');
        $this->post("/tasks/{$t->id}/transition", ['action' => 'request_edits', 'comment' => 'Be more specific'])->assertSessionHas('status');
        $t->refresh();
        $this->assertSame(['pending', 'not_started', 'Be more specific'], [$t->review_status, $t->execution_status, $t->edit_request]);
        $this->get("/tasks/{$t->id}")->assertSee('Changes requested');
    }

    public function test_assignment_is_limited_to_people_with_client_access(): void
    {
        $c = $this->client();
        $insider = $this->member(['name' => 'Insider']);
        $outsider = $this->member(['name' => 'Outsider']);
        $this->assignTo($insider, $c);
        $t = $this->task($c);
        $this->actingAs($this->admin());
        $this->patch("/tasks/{$t->id}/assign", ['assigned_to' => $outsider->id])->assertSessionHas('error');
        $this->assertNull($t->fresh()->assigned_to);
        $this->patch("/tasks/{$t->id}/assign", ['assigned_to' => $insider->id])->assertSessionHas('status');
        $this->assertSame($insider->id, $t->fresh()->assigned_to);
        $this->get('/tasks?assignee=me')->assertDontSee($t->task_uid);
        $this->actingAs($insider)->get('/tasks?assignee=me')->assertSee($t->task_uid);
        $this->actingAs($this->admin())->patch("/tasks/{$t->id}/assign", ['assigned_to' => ''])->assertSessionHas('status');
        $this->assertNull($t->fresh()->assigned_to);
    }

    // ------------------------------------------------------------------ Reports

    public function test_time_saved_calculation_never_invents_values(): void
    {
        $this->assertSame(['saved' => 60.0, 'percent' => 75.0], TimeSavings::calculate(80, 20));
        $this->assertSame(['saved' => -10.0, 'percent' => -50.0], TimeSavings::calculate(20, 30));
        $this->assertSame(['saved' => null, 'percent' => null], TimeSavings::calculate(null, 20));
        $this->assertSame(['saved' => null, 'percent' => null], TimeSavings::calculate(80, null));
        $this->assertSame(['saved' => null, 'percent' => null], TimeSavings::calculate(0, 5));
        $this->assertSame(['saved' => 0.0, 'percent' => 0.0], TimeSavings::calculate(30, 30));
    }

    public function test_reports_show_live_counts_save_time_and_export_safely(): void
    {
        $this->actingAs($this->admin());
        $c = $this->client(['name' => '=cmd|calc']);
        $t = $this->task($c);
        $tt = TimeTracking::create(['client_id' => $c->id, 'analysis_run_id' => $t->analysis_run_id, 'cycle_label' => '23 Nov – 29 Nov 2026', 'tasks_generated' => 1, 'opportunities_detected' => 1]);

        $this->get('/reports')->assertOk()->assertSee('23 Nov')->assertSee('n/a');
        $this->put("/reports/time/{$tt->id}", ['manual_review_minutes' => 80, 'ai_assisted_review_minutes' => 20, 'human_review_minutes' => 12])->assertSessionHas('status');
        $this->put("/reports/time/{$tt->id}", ['manual_review_minutes' => -1])->assertSessionHasErrors('manual_review_minutes');
        $this->get('/reports')->assertSee('+60.0 min')->assertSee('+75.0%');

        $this->post("/tasks/{$t->id}/transition", ['action' => 'accept']);
        $csv = $this->get('/reports/export')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->streamedContent();
        $this->assertStringContainsString("'=cmd|calc", $csv, 'formula injection neutralised');
        $this->assertStringContainsString($t->task_uid, $csv);
        $this->assertStringContainsString("/tasks/{$t->id}", $csv);
        $this->assertStringContainsString('75', $csv);
    }

    public function test_reports_are_isolated_and_cycles_can_be_compared(): void
    {
        $mine = $this->client();
        $other = $this->client();
        $member = $this->member();
        $this->assignTo($member, $mine);
        $a = TimeTracking::create(['client_id' => $mine->id, 'cycle_label' => 'Cycle A', 'tasks_generated' => 2, 'manual_review_minutes' => 60, 'ai_assisted_review_minutes' => 30]);
        $b = TimeTracking::create(['client_id' => $mine->id, 'cycle_label' => 'Cycle B', 'tasks_generated' => 3]);
        $x = TimeTracking::create(['client_id' => $other->id, 'cycle_label' => 'Hidden cycle']);
        $this->actingAs($member);
        $this->get('/reports')->assertOk()->assertSee('Cycle A')->assertDontSee('Hidden cycle');
        $this->get("/reports?a={$a->id}&b={$b->id}")->assertOk()->assertSee('Compare two cycles')->assertSee('B − A');
        $this->put("/reports/time/{$x->id}", ['manual_review_minutes' => 5])->assertForbidden();
        $this->assertStringNotContainsString('Hidden cycle', $this->get('/reports/export')->streamedContent());
    }

    // ------------------------------------------------------------------ Dashboard

    public function test_dashboard_shows_real_opportunity_and_task_counts(): void
    {
        $this->actingAs($this->admin());
        $this->get('/dashboard')->assertOk();
        $t = $this->task($this->client());
        $t->opportunity->analysisRun()->update(['status' => 'completed', 'stage' => 'done']);
        $html = $this->get('/dashboard')->assertOk()->assertSee('Recent tasks')->assertSee('Weekly runs are switched off')->getContent();
        $this->assertStringContainsString($t->task_uid, $html);
        $this->assertStringContainsString('Review pending tasks', $html);
    }
}
