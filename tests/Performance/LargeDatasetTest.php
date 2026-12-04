<?php

namespace Tests\Performance;

use App\Models\ActivityLog;
use App\Models\AutomationCycle;
use App\Models\Client;
use App\Services\Analysis\AnalysisPipeline;
use App\Services\Automation\AutomationEngine;
use App\Services\Gsc\ComparisonPeriods;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Step 36. Run explicitly:  php artisan test --testsuite=Performance
 * Synthetic data (labelled as such). Numbers depend on this machine and its local MariaDB: they are an indication
 * for relative sizing, NOT a measurement of the production shared host. Budgets are deliberately generous.
 */
class LargeDatasetTest extends TestCase
{
    use RefreshDatabase;

    private const PAGES = 20000;
    private const QUERIES = 20000;

    private function report(string $label, float $seconds, ?int $peakBytes = null, string $extra = ''): void
    {
        fwrite(STDERR, sprintf("\n[PERF] %-58s %8.2fs %s %s", $label, $seconds, $peakBytes ? sprintf('peak %.0f MB', $peakBytes / 1048576) : '', $extra));
    }

    /** Insert a stored snapshot with many rows directly (chunked), including real declines and a few low-CTR queries. */
    private function bigSnapshot(Client $client, ComparisonPeriods $p): int
    {
        $property = $client->gscConnection->property_identifier;
        $run = \App\Models\GscFetchRun::create([
            'client_id' => $client->id, 'gsc_connection_id' => $client->gscConnection->id, 'trigger' => 'manual', 'property_identifier' => $property, 'search_type' => 'web',
            'current_start' => $p->currentStart, 'current_end' => $p->currentEnd, 'previous_start' => $p->previousStart, 'previous_end' => $p->previousEnd,
            'status' => 'completed', 'data_state' => 'all', 'completeness' => ['is_complete' => true], 'data_gaps' => [], 'stats' => [], 'started_at' => now(), 'finished_at' => now(),
        ]);
        $now = now()->toDateTimeString();
        $base = fn ($period) => ['client_id' => $client->id, 'gsc_fetch_run_id' => $run->id, 'property_identifier' => $property, 'search_type' => 'web', 'period' => $period,
            'start_date' => $period === 'current' ? $p->currentStart : $p->previousStart, 'end_date' => $period === 'current' ? $p->currentEnd : $p->previousEnd, 'fetched_at' => $now, 'created_at' => $now, 'updated_at' => $now];

        mt_srand($client->id * 7919);
        foreach (['gsc_page_data' => ['page', 'page_hash', self::PAGES, 'https://big.test/p/'], 'gsc_query_data' => ['query', 'query_hash', self::QUERIES, 'query term ']] as $table => [$col, $hashCol, $n, $prefix]) {
            foreach (['previous', 'current'] as $period) {
                $buf = [];
                for ($i = 1; $i <= $n; $i++) {
                    $prevClicks = mt_rand(0, 60);
                    $impr = mt_rand(20, 4000);
                    $clicks = $period === 'previous' ? $prevClicks : (int) max(0, $prevClicks - (($i % 25 === 0) ? mt_rand(5, 30) : mt_rand(-3, 3)));
                    $label = $prefix.$i;
                    $buf[] = $base($period) + [$col => $label, $hashCol => sha1($label), 'clicks' => $clicks, 'impressions' => max($impr, $clicks), 'ctr' => $impr ? $clicks / $impr : 0, 'position' => mt_rand(10, 300) / 10]
                        + ($table === 'gsc_query_data' ? ['page' => null, 'page_hash' => ''] : []);
                    if (count($buf) >= 1000) {
                        DB::table($table)->insert($buf);
                        $buf = [];
                    }
                }
                $buf && DB::table($table)->insert($buf);
            }
        }
        foreach (['previous' => [90000, 4000000, 8.1], 'current' => [84000, 4100000, 8.4]] as $period => [$c, $i, $pos]) {
            DB::table('gsc_property_data')->insert($base($period) + ['granularity' => 'total', 'row_key' => 'total', 'data_date' => null, 'is_incomplete' => false, 'clicks' => $c, 'impressions' => $i, 'ctr' => $c / $i, 'position' => $pos]);
        }

        return $run->id;
    }

    public function test_several_clients_with_large_snapshots_analyse_within_budget(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00', 'Asia/Kolkata'));
        $p = ComparisonPeriods::latestComplete();
        $clients = [];
        $t = microtime(true);
        for ($k = 1; $k <= 3; $k++) {
            $clients[] = $c = $this->connectedClient(['name' => "PERF {$k}", 'automation_enabled' => true]);
            $this->bigSnapshot($c, $p);
        }
        $this->report('seed 3 clients x (20k pages + 20k queries) x 2 periods', microtime(true) - $t, null, '= '.number_format(DB::table('gsc_page_data')->count() + DB::table('gsc_query_data')->count()).' rows');

        $pipeline = app(AnalysisPipeline::class);
        $worst = 0;
        foreach ($clients as $c) {
            DB::enableQueryLog();
            $t = microtime(true);
            $run = $pipeline->runToCompletion($pipeline->start($c, $p, 'web', null, 'scheduled', ['use_stored' => true]));
            $dt = microtime(true) - $t;
            $q = count(DB::getQueryLog());
            DB::disableQueryLog();
            $worst = max($worst, $dt);
            $this->report("analysis {$c->name} (detect on 40k+40k rows)", $dt, memory_get_peak_usage(true), "{$run->opportunities_count} opportunities, {$q} queries, status {$run->status}");
            $this->assertContains($run->status, ['completed', 'partial']);
            $this->assertLessThan(60, $dt, 'one client analysis must stay far below typical shared-hosting request/CLI limits');
        }
        $this->assertLessThan(256 * 1048576, memory_get_peak_usage(true), 'peak memory under 256 MB');

        // Every list page must stay fast with these volumes.
        $this->actingAs($this->admin());
        foreach (['/opportunities', '/analysis', '/tasks', '/reports', '/dashboard', '/gsc?client='.$clients[0]->id.'&tab=pages', '/gsc?client='.$clients[0]->id.'&tab=queries&sort=cur_clicks&dir=asc', '/gsc?client='.$clients[0]->id.'&tab=pages&search=p/19'] as $u) {
            $t = microtime(true);
            $this->get($u)->assertOk();
            $dt = microtime(true) - $t;
            $this->report("GET {$u}", $dt);
            $this->assertLessThan(8, $dt, "{$u} too slow with large datasets");
        }
    }

    public function test_scheduled_cycle_for_many_clients_is_bounded_per_tick_and_finishes_across_ticks(): void
    {
        $this->fakeGsc()->pageCount = 300;
        $this->gsc->queryCount = 300;
        $e = app(AutomationEngine::class);
        $e->saveSettings(['enabled' => true, 'run_day' => 'monday', 'run_time' => '09:00', 'timezone' => 'Asia/Kolkata', 'comparison_method' => 'friday_thursday', 'task_cap' => 3, 'retry_enabled' => true, 'retry_attempts' => 2, 'retry_interval_minutes' => 60], null, CarbonImmutable::parse('2026-12-01 10:00', 'Asia/Kolkata'));
        for ($i = 1; $i <= 8; $i++) {
            $this->connectedClient(['name' => "MANY {$i}", 'automation_enabled' => true]);
        }
        $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00', 'Asia/Kolkata'));
        // A tiny per-tick budget forces the work to spread over several ticks (shared-hosting time limits).
        config(['automation.tick_budget_seconds' => 5]);
        $ticks = 0;
        $t = microtime(true);
        while ($ticks < 40 && (AutomationCycle::count() === 0 || AutomationCycle::whereIn('status', ['pending', 'running'])->exists())) {
            $r = $e->tick('cron', true, CarbonImmutable::parse('2026-12-07 09:00', 'Asia/Kolkata')->addMinutes($ticks));
            $ticks++;
        }
        $this->report('8 clients scheduled, 5s budget per tick', microtime(true) - $t, memory_get_peak_usage(true), "{$ticks} tick(s)");
        $this->assertSame(8, AutomationCycle::count());
        $this->assertSame(0, AutomationCycle::whereIn('status', ['pending', 'running'])->count(), 'all clients reached a final or waiting state');
        $this->assertSame(8, DB::table('analysis_runs')->count(), 'exactly one analysis per client');
    }

    public function test_activity_log_search_stays_fast_with_many_rows(): void
    {
        $now = now()->toDateTimeString();
        $events = ['auth.login', 'gsc.fetch_started', 'analysis.finished', 'task.created', 'scheduler.heartbeat'];
        $buf = [];
        $t = microtime(true);
        for ($i = 1; $i <= 100000; $i++) {
            $buf[] = ['event' => $events[$i % 5], 'status' => $i % 7 ? 'info' : 'failure', 'description' => "synthetic entry {$i}", 'created_at' => $now];
            if (count($buf) >= 2000) {
                DB::table('activity_logs')->insert($buf);
                $buf = [];
            }
        }
        $this->report('seed 100,000 activity-log rows', microtime(true) - $t);
        $this->actingAs($this->admin());
        foreach (['/activity-logs', '/activity-logs?status=failure', '/activity-logs?event=scheduler', '/activity-logs?q=entry%2099999', '/activity-logs?page=500'] as $u) {
            $t = microtime(true);
            $this->get($u)->assertOk();
            $dt = microtime(true) - $t;
            $this->report("GET {$u}", $dt);
            $this->assertLessThan(5, $dt);
        }
        $t = microtime(true);
        config(['automation.log_retention_days' => 0, 'automation.heartbeat_retention_days' => 0]);
        $this->artisan('seo:prune-logs')->assertExitCode(0);
        $this->report('prune 100,000 rows', microtime(true) - $t);
        $this->assertSame(0, ActivityLog::where('event', 'scheduler.heartbeat')->count());
    }
}
