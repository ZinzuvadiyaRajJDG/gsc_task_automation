<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\AutomationCycle;
use App\Models\Client;
use App\Services\ActivityLogger;
use App\Services\Automation\AutomationEngine;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Steps 32 and 34: Automation Settings page and the Activity Logs viewer. */
class Day3UiTest extends TestCase
{
    use RefreshDatabase;

    private function valid(array $over = []): array
    {
        return $over + ['enabled' => '1', 'run_day' => 'monday', 'run_time' => '09:00', 'timezone' => 'Asia/Kolkata', 'comparison_method' => 'friday_thursday', 'task_cap' => 3, 'retry_enabled' => '1', 'retry_attempts' => 2, 'retry_interval_minutes' => 60];
    }

    // ------------------------------------------------------------ automation settings

    public function test_only_administrators_can_see_or_change_automation_settings(): void
    {
        $member = $this->member();
        $this->actingAs($member);
        $this->get('/settings/automation')->assertForbidden();
        $this->put('/settings/automation', $this->valid())->assertForbidden();
        $this->post('/settings/automation/run-now')->assertForbidden();
        $this->post('/settings/automation/test')->assertForbidden();
        $this->assertFalse(app(AutomationEngine::class)->settings()->enabled);

        auth()->logout();
        $this->get('/settings/automation')->assertRedirect('/login');
    }

    public function test_page_shows_honest_state_with_no_heartbeat(): void
    {
        $this->actingAs($this->admin());
        $this->get('/settings/automation')->assertOk()
            ->assertSee('No cron heartbeat yet')
            ->assertSee('Run Now')->assertSee('Test Scheduler')->assertSee('View Logs')
            ->assertSee('schedule:run')
            ->assertSee('Not scheduled')
            ->assertDontSee('Last cron heartbeat');
    }

    public function test_saving_settings_validates_and_persists_and_is_logged(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);
        $this->put('/settings/automation', $this->valid(['task_cap' => 4]))->assertSessionHasErrors('task_cap');
        $this->put('/settings/automation', $this->valid(['run_time' => '25:00']))->assertSessionHasErrors('run_time');
        $this->put('/settings/automation', $this->valid(['run_day' => 'someday']))->assertSessionHasErrors('run_day');
        $this->put('/settings/automation', $this->valid(['timezone' => 'Mars/Base']))->assertSessionHasErrors('timezone');
        $this->put('/settings/automation', $this->valid(['comparison_method' => 'x']))->assertSessionHasErrors('comparison_method');
        $this->put('/settings/automation', $this->valid(['retry_attempts' => 9]))->assertSessionHasErrors('retry_attempts');
        $this->put('/settings/automation', $this->valid(['retry_interval_minutes' => 1]))->assertSessionHasErrors('retry_interval_minutes');
        $this->assertFalse(app(AutomationEngine::class)->settings()->enabled, 'nothing is saved on a validation error');

        $this->put('/settings/automation', $this->valid(['run_day' => 'tuesday', 'run_time' => '07:30', 'task_cap' => 2, 'retry_enabled' => '0', 'comparison_method' => 'monday_sunday']))->assertSessionHasNoErrors()->assertRedirect();
        $s = app(AutomationEngine::class)->settings();
        $this->assertTrue($s->enabled);
        $this->assertSame('tuesday', $s->run_day);
        $this->assertSame('07:30', $s->run_time);
        $this->assertSame(2, (int) $s->task_cap);
        $this->assertFalse($s->retry_enabled);
        $this->assertSame('monday_sunday', $s->comparison_method);
        $log = ActivityLog::where('event', 'settings.automation_updated')->latest('id')->first();
        $this->assertSame($admin->id, $log->user_id);
        $this->assertArrayHasKey('run_day', $log->context['changes']);
        $this->get('/settings/automation')->assertOk()->assertSee('Tuesday')->assertSee('Next run');
    }

    public function test_test_scheduler_records_a_test_heartbeat_that_is_not_cron_evidence(): void
    {
        $this->actingAs($this->admin());
        $this->post('/settings/automation/test')->assertRedirect()->assertSessionHas('status');
        $s = app(AutomationEngine::class)->settings();
        $this->assertSame('test', $s->last_tick_source);
        $this->assertNull($s->last_cron_heartbeat_at);
        $this->get('/settings/automation')->assertSee('No cron heartbeat yet');
    }

    public function test_health_page_turns_healthy_only_after_a_real_cron_tick(): void
    {
        $this->actingAs($this->admin());
        $this->artisan('seo:tick', ['--source' => 'cron'])->assertExitCode(0);
        $this->get('/settings/automation')->assertSee('Last cron heartbeat');
    }

    public function test_run_now_dispatches_for_enabled_clients_only_and_is_idempotent(): void
    {
        $this->fakeGsc();
        $this->actingAs($this->admin());
        $on = $this->connectedClient(['automation_enabled' => true]);
        $off = $this->connectedClient(['automation_enabled' => false]);
        $this->travelTo(CarbonImmutable::parse('2026-12-07 09:30', 'Asia/Kolkata'));
        $this->post('/settings/automation/run-now')->assertRedirect()->assertSessionHas('status');
        $this->assertSame(1, AutomationCycle::count());
        $this->assertSame($on->id, AutomationCycle::first()->client_id);
        $this->assertSame(0, AutomationCycle::where('client_id', $off->id)->count());
        $this->post('/settings/automation/run-now')->assertRedirect();
        $this->assertSame(1, AutomationCycle::count(), 'a second click never creates a second cycle for the same periods');
        $this->get('/settings/automation')->assertOk()->assertSee('27 Nov')->assertSee('2026');
    }

    public function test_manual_cycle_retry_requires_admin_and_a_retryable_state(): void
    {
        $c = $this->connectedClient(['automation_enabled' => true]);
        $cy = AutomationCycle::create(['client_id' => $c->id, 'current_start' => '2026-11-27', 'current_end' => '2026-12-03', 'previous_start' => '2026-11-20', 'previous_end' => '2026-11-26', 'method' => 'friday_thursday', 'status' => 'completed']);
        $this->actingAs($this->member());
        $this->post("/settings/automation/cycles/{$cy->id}/retry")->assertForbidden();
        $this->actingAs($this->admin());
        $this->post("/settings/automation/cycles/{$cy->id}/retry")->assertRedirect()->assertSessionHas('error');
        $this->assertSame('completed', $cy->fresh()->status);
    }

    public function test_client_toggle_is_available_from_the_automation_page(): void
    {
        $this->actingAs($this->admin());
        $c = $this->connectedClient(['automation_enabled' => false]);
        $this->get('/settings/automation')->assertSee($c->name);
        $this->patch("/clients/{$c->id}/automation")->assertRedirect();
        $this->assertTrue($c->fresh()->automation_enabled);
    }

    // ------------------------------------------------------------ activity logs

    public function test_logs_page_requires_login_and_shows_events(): void
    {
        $this->get('/activity-logs')->assertRedirect('/login');
        $this->actingAs($this->admin());
        app(ActivityLogger::class)->log('client.created', 'success', 'Created client Acme');
        $this->get('/activity-logs')->assertOk()->assertSee('client.created')->assertSee('Created client Acme');
    }

    public function test_logs_filter_by_search_event_status_client_user_and_date(): void
    {
        $admin = $this->admin();
        $other = $this->member(['name' => 'Olive Other']);
        $acme = $this->client(['name' => 'Acme Co']);
        $log = app(ActivityLogger::class);
        $log->log('gsc.fetch_started', 'info', 'Fetching alpha', [], $acme, null, $admin->id);
        $log->log('gsc.test_failed', 'failure', 'Connection test failed beta', [], null, null, $other->id);
        $log->log('task.approved', 'success', 'Approved gamma', [], null, null, $admin->id);
        $log->log('scheduler.cycle_failed', 'failure', 'Cycle failed delta', [], $acme);
        ActivityLog::where('description', 'Approved gamma')->update(['created_at' => '2026-01-15 10:00:00']);
        $this->actingAs($admin);

        $this->get('/activity-logs?q=beta')->assertSee('beta')->assertDontSee('alpha');
        $this->get('/activity-logs?event=gsc')->assertSee('alpha')->assertSee('beta')->assertDontSee('gamma')->assertDontSee('delta');
        $this->get('/activity-logs?event=task.approved')->assertSee('gamma')->assertDontSee('alpha');
        $this->get('/activity-logs?status=failure')->assertSee('beta')->assertSee('delta')->assertDontSee('alpha');
        $this->get("/activity-logs?client={$acme->id}")->assertSee('alpha')->assertSee('delta')->assertDontSee('beta');
        $this->get("/activity-logs?user={$other->id}")->assertSee('beta')->assertDontSee('alpha');
        $this->get('/activity-logs?from=2026-01-01&to=2026-01-31')->assertSee('gamma')->assertDontSee('alpha');
        $this->get('/activity-logs?status=bogus')->assertSessionHasErrors('status');
        $this->get('/activity-logs?q=nothing-matches-this')->assertSee('No log entries match these filters');
    }

    public function test_members_only_see_their_own_actions_and_their_clients_events(): void
    {
        $member = $this->member();
        $mine = $this->client(['name' => 'Mine Ltd']);
        $theirs = $this->client(['name' => 'Theirs Ltd']);
        $member->clients()->attach($mine->id);
        $log = app(ActivityLogger::class);
        $log->log('client.updated', 'success', 'own action visible', [], null, null, $member->id);
        $log->log('gsc.fetch_started', 'info', 'assigned client event visible', [], $mine);
        $log->log('gsc.fetch_started', 'info', 'other client event HIDDEN', [], $theirs);
        $log->log('settings.general_updated', 'success', 'admin settings change HIDDEN', [], null, null, $this->admin()->id);
        $this->actingAs($member);
        $this->get('/activity-logs')->assertOk()->assertSee('own action visible')->assertSee('assigned client event visible')
            ->assertDontSee('other client event HIDDEN')->assertDontSee('admin settings change HIDDEN');
        $this->get("/activity-logs?client={$theirs->id}")->assertDontSee('other client event HIDDEN');
        $this->get('/activity-logs?user='.$this->admin()->id)->assertOk()->assertDontSee('HIDDEN');
    }

    public function test_log_output_is_escaped_and_secrets_never_appear(): void
    {
        $this->actingAs($this->admin());
        app(ActivityLogger::class)->log('client.updated', 'info', '<script>alert(1)</script>', ['api_key' => 'AIzaSECRET123', 'note' => '<b>x</b>', 'nested' => ['password' => 'hunter2']]);
        // A row written by something that did not sanitise is still scrubbed when displayed.
        ActivityLog::create(['event' => 'legacy.event', 'status' => 'info', 'description' => 'legacy', 'context' => ['refresh_token' => 'LEAKME']]);
        $res = $this->get('/activity-logs')->assertOk();
        $res->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;', false);
        $res->assertDontSee('AIzaSECRET123')->assertDontSee('hunter2')->assertDontSee('LEAKME')->assertSee('[redacted]');
        $res->assertDontSee('<b>x</b>', false);
    }

    public function test_logs_are_paginated(): void
    {
        $this->actingAs($this->admin());
        $log = app(ActivityLogger::class);
        for ($i = 1; $i <= 65; $i++) {
            $log->log('client.updated', 'info', "entry-{$i}");
        }
        $this->get('/activity-logs')->assertSee('entry-65')->assertDontSee('entry-1<')->assertSee('Showing 1–30');
        $this->get('/activity-logs?page=3')->assertSee('entry-1<', false);
    }

    public function test_navigation_no_longer_marks_automation_or_logs_as_coming_soon(): void
    {
        $this->actingAs($this->admin());
        $this->get('/dashboard')->assertOk()->assertDontSee('Not available yet')->assertSee('Activity Logs');
        $this->get('/modules/automation')->assertNotFound();
    }

    public function test_every_client_with_automation_appears_with_its_latest_cycle(): void
    {
        $this->actingAs($this->admin());
        $c = $this->connectedClient(['automation_enabled' => true, 'name' => 'Cycle Client']);
        AutomationCycle::create(['client_id' => $c->id, 'current_start' => '2026-11-27', 'current_end' => '2026-12-03', 'previous_start' => '2026-11-20', 'previous_end' => '2026-11-26', 'method' => 'friday_thursday', 'status' => 'waiting_for_data', 'reason' => 'Data not final <b>yet</b>', 'next_attempt_at' => now()->addHour()]);
        $this->get('/settings/automation')->assertOk()->assertSee('Cycle Client')->assertSee('Waiting for data')->assertSee('Data not final')->assertDontSee('<b>yet</b>', false);
    }
}
