<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Services\ActivityLogger;
use App\Services\Gsc\ComparisonPeriods;
use App\Services\Gsc\GscCollector;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DashboardAndIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_counts_reconcile_with_the_database(): void
    {
        $this->actingAs($this->admin());
        $this->connectedClient();
        $this->connectedClient(['status' => 'inactive']);
        $this->client();
        $res = $this->get('/dashboard')->assertOk();
        $stats = $res->original->getData()['stats'];
        $this->assertSame(3, $stats['total']);
        $this->assertSame(2, $stats['active']);
        $this->assertSame(2, $stats['connected']);
        $this->assertNull($stats['latest_fetch']);
        $res->assertSee('No Search Console data collected yet')->assertSee('No fetch yet');
    }

    public function test_dashboard_metrics_equal_stored_property_totals(): void
    {
        $this->fakeGsc();
        $client = $this->connectedClient(['name' => 'Metrics Co']);
        $run = app(GscCollector::class)->collect($client, ComparisonPeriods::latestComplete());
        $cur = $run->propertyRows()->where('granularity', 'total')->where('period', 'current')->first();
        $this->actingAs($this->admin())->get('/dashboard')->assertSee(number_format($cur->clicks))->assertSee(number_format($cur->impressions))->assertSee(number_format($cur->ctr * 100, 2).'%')->assertSee('Metrics Co');
    }

    public function test_dashboard_is_isolated_per_member(): void
    {
        $m = $this->member();
        $mine = $this->client(['name' => 'Visible Co']);
        $hidden = $this->client(['name' => 'Hidden Co']);
        $mine->users()->attach($m);
        app(ActivityLogger::class)->log('client.updated', 'info', 'Visible event', [], $mine, null, $m->id);
        app(ActivityLogger::class)->log('client.updated', 'info', 'Hidden event', [], $hidden, null, $m->id);
        $res = $this->actingAs($m)->get('/dashboard')->assertSee('Visible Co')->assertDontSee('Hidden Co')->assertSee('Visible event')->assertDontSee('Hidden event');
        $this->assertSame(1, $res->original->getData()['stats']['total']);
    }

    public function test_dashboard_with_no_clients_is_an_honest_empty_state(): void
    {
        $this->actingAs($this->member())->get('/dashboard')->assertOk()->assertSee('No clients yet');
    }

    public function test_all_required_tables_exist_with_core_columns(): void
    {
        foreach (['users', 'clients', 'gsc_connections', 'gsc_page_data', 'gsc_query_data', 'gsc_property_data', 'analysis_runs', 'seo_opportunities', 'seo_tasks', 'task_reviews', 'task_activity_logs', 'seo_rules', 'automation_settings', 'activity_logs', 'time_tracking', 'ai_request_logs', 'application_settings', 'gsc_fetch_runs', 'client_user', 'seo_rule_changes'] as $t) {
            $this->assertTrue(Schema::hasTable($t), "missing table {$t}");
        }
        $this->assertTrue(Schema::hasColumns('gsc_page_data', ['client_id', 'gsc_fetch_run_id', 'period', 'start_date', 'end_date', 'page_hash', 'clicks', 'impressions', 'ctr', 'position', 'fetched_at']));
        $this->assertTrue(Schema::hasColumns('seo_tasks', ['task_uid', 'review_status', 'execution_status', 'open_key', 'original_ai_content', 'assigned_to']));
    }

    public function test_foreign_keys_protect_history_from_accidental_deletes(): void
    {
        $this->fakeGsc();
        $client = $this->connectedClient();
        app(GscCollector::class)->collect($client, ComparisonPeriods::latestComplete());
        $this->expectException(QueryException::class);
        $client->delete(); // RESTRICT: evidence must never silently disappear
    }

    public function test_unique_constraints_prevent_duplicate_clients_tasks_and_rules(): void
    {
        $this->client(['name' => 'Dup', 'website_host' => 'dup.example']);
        try {
            $this->client(['name' => 'Dup2', 'website_host' => 'dup.example']);
            $this->fail('duplicate host');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $c = $this->client();
        $row = ['task_uid' => 'TSK-1', 'client_id' => $c->id, 'title' => 't', 'type' => 'click_decline', 'priority' => 'high', 'canonical_key' => 'k', 'open_key' => 'open-1'];
        \App\Models\SeoTask::create($row);
        try {
            \App\Models\SeoTask::create(['task_uid' => 'TSK-2'] + $row);
            $this->fail('duplicate open task allowed');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
        \App\Models\SeoTask::where('task_uid', 'TSK-1')->update(['open_key' => null]);
        \App\Models\SeoTask::create(['task_uid' => 'TSK-3'] + $row);
        $this->assertSame(2, \App\Models\SeoTask::count());

        \App\Models\SeoRule::create(['scope_key' => 'global', 'rule_key' => 'min_clicks', 'value' => 5]);
        $this->expectException(QueryException::class);
        \App\Models\SeoRule::create(['scope_key' => 'global', 'rule_key' => 'min_clicks', 'value' => 6]);
    }

    public function test_relationships_and_json_casts_work(): void
    {
        $c = $this->client();
        $u = $this->member();
        $c->users()->attach($u);
        $this->assertTrue($c->users->contains($u));
        $this->assertTrue($u->clients->contains($c));
        $conn = \App\Models\GscConnection::create(['client_id' => $c->id, 'auth_type' => 'oauth', 'status' => 'connected', 'property_identifier' => 'x']);
        $this->assertSame($c->id, $conn->client->id);
        $this->assertSame($conn->id, $c->fresh()->gscConnection->id);
        $run = \App\Models\AnalysisRun::create(['client_id' => $c->id, 'current_start' => '2026-11-23', 'current_end' => '2026-11-29', 'previous_start' => '2026-11-16', 'previous_end' => '2026-11-22', 'rules_snapshot' => ['a' => 1]]);
        $this->assertSame(['a' => 1], $run->fresh()->rules_snapshot);
    }

    public function test_activity_logger_redacts_secrets_and_truncates(): void
    {
        $log = app(ActivityLogger::class)->log('x.test', 'info', 'd', [
            'password' => 'p', 'refresh_token' => 'r', 'nested' => ['api_key' => 'k', 'ok' => 'fine'], 'Authorization' => 'Bearer zzz',
            'status_code' => 200, 'long' => str_repeat('a', 900), 'code' => 'oauthcode', 'state' => 's',
        ]);
        $ctx = $log->fresh()->context;
        $this->assertSame('[redacted]', $ctx['password']);
        $this->assertSame('[redacted]', $ctx['refresh_token']);
        $this->assertSame('[redacted]', $ctx['nested']['api_key']);
        $this->assertSame('fine', $ctx['nested']['ok']);
        $this->assertSame('[redacted]', $ctx['Authorization']);
        $this->assertSame('[redacted]', $ctx['code']);
        $this->assertSame(200, $ctx['status_code']);
        $this->assertSame(500, strlen($ctx['long']));
    }

    public function test_every_authenticated_page_renders_without_errors_for_admin(): void
    {
        $this->fakeGsc();
        $this->actingAs($this->admin());
        $c = $this->connectedClient();
        app(GscCollector::class)->collect($c, ComparisonPeriods::latestComplete());
        foreach (['/dashboard', '/clients', '/clients/create', "/clients/{$c->id}", "/clients/{$c->id}/edit", '/gsc', '/settings/general', '/settings/gsc', '/settings/gemini', '/users', '/users/create', '/settings/seo-rules', '/opportunities', '/tasks', '/analysis', '/analysis/create', '/reports', '/settings/automation', '/activity-logs'] as $u) {
            $this->get($u)->assertOk();
        }
    }

    /** Guards against template syntax mistakes (e.g. a directive glued to a word, which Blade silently skips) on every view. */
    public function test_every_blade_view_compiles_to_valid_php(): void
    {
        $compiler = app('blade.compiler');
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS));
        $n = 0;
        foreach ($files as $f) {
            if (! str_ends_with($f->getFilename(), '.blade.php')) {
                continue;
            }
            $n++;
            $src = file_get_contents($f->getPathname());
            $this->assertDoesNotMatchRegularExpression('/[A-Za-z0-9_]@(if|endif|foreach|endforeach|else|elseif|can|endcan|unless|endunless|forelse|endforelse|php)/', $src, $f->getPathname().' has a directive glued to a word');
            try {
                token_get_all($compiler->compileString($src), TOKEN_PARSE);
            } catch (\ParseError $e) {
                $this->fail($f->getPathname().': '.$e->getMessage());
            }
        }
        $this->assertGreaterThan(20, $n);
    }
}
