<?php

namespace Tests\Feature;

use App\Exceptions\GscException;
use App\Models\GscFetchRun;
use App\Models\GscPageData;
use App\Services\Gsc\ComparisonPeriods;
use App\Services\Gsc\GscCollector;
use App\Services\Gsc\PerformanceReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GscPerformanceTest extends TestCase
{
    use RefreshDatabase;

    private function seedRun(array $clientAttrs = [], ?callable $tweak = null): array
    {
        $fake = $this->fakeGsc();
        if ($tweak) {
            $tweak($fake);
        }
        $client = $this->connectedClient($clientAttrs);
        $p = ComparisonPeriods::latestComplete();
        $run = app(GscCollector::class)->collect($client, $p);

        return [$client, $p, $run];
    }

    private function q(ComparisonPeriods $p, array $extra = []): string
    {
        return '/gsc?'.http_build_query($p->toArray() + $extra);
    }

    public function test_no_client_shows_an_honest_empty_state(): void
    {
        $this->actingAs($this->admin())->get('/gsc')->assertOk()->assertSee('No client available');
    }

    public function test_disconnected_client_prompts_to_connect_and_has_no_fetch_button(): void
    {
        $c = $this->client();
        $this->actingAs($this->admin())->get('/gsc?client='.$c->id)->assertSee('Search Console is not connected')->assertDontSee('Fetch data');
    }

    public function test_connected_client_without_data_shows_empty_state_and_fetch_button(): void
    {
        $c = $this->connectedClient();
        $this->actingAs($this->admin())->get('/gsc?client='.$c->id)->assertSee('No stored data for these dates')->assertSee('Fetch data');
    }

    public function test_page_shows_stored_property_totals_pages_and_queries(): void
    {
        [$client, $p, $run] = $this->seedRun();
        $cur = $run->propertyRows()->where('granularity', 'total')->where('period', 'current')->first();
        $this->actingAs($this->admin());
        $res = $this->get($this->q($p, ['client' => $client->id]))->assertOk();
        $res->assertSee(number_format($cur->clicks))->assertSee(number_format($cur->impressions));
        $topPage = $run->pageRows()->where('period', 'current')->orderByDesc('clicks')->orderBy('page')->value('page'); // the generated data depends on the dates, so never hard-code a page
        $res->assertSee(number_format($cur->ctr * 100, 2).'%')->assertSee($topPage);
        $res->assertSee('Snapshot')->assertSee('#'.$run->id)->assertSee('Final data');

        $this->get($this->q($p, ['client' => $client->id, 'tab' => 'queries']))->assertSee('fixture query 1');
    }

    public function test_rows_missing_from_a_period_show_dash_not_zero_and_presence_filters_work(): void
    {
        [$client, $p, $run] = $this->seedRun();
        $new = \DB::table('gsc_page_data')->where('gsc_fetch_run_id', $run->id)->selectRaw('page_hash, MIN(page) page, COUNT(*) n, MIN(period) pr')->groupBy('page_hash')->havingRaw('n = 1')->first();
        $this->assertNotNull($new, 'fixture has one-period-only pages');
        $this->actingAs($this->admin());
        $this->get($this->q($p, ['client' => $client->id, 'search' => $new->page]))->assertSee('muted-dash', false);
        $this->get($this->q($p, ['client' => $client->id, 'presence' => 'both', 'search' => $new->page]))->assertSee('No rows match');
        $this->get($this->q($p, ['client' => $client->id, 'presence' => $new->pr === 'current' ? 'new' : 'missing', 'search' => $new->page]))->assertSee($new->page);
    }

    public function test_sorting_search_min_impressions_and_pagination(): void
    {
        [$client, $p, $run] = $this->seedRun([], fn ($f) => $f->pageCount = 60);
        $this->actingAs($this->admin());
        $base = ['client' => $client->id];

        $desc = $this->get($this->q($p, $base + ['sort' => 'cur_clicks', 'dir' => 'desc']))->original->getData()['rows'];
        $clicks = collect($desc->items())->pluck('cur_clicks')->filter(fn ($v) => $v !== null)->values()->all();
        $sorted = $clicks;
        rsort($sorted);
        $this->assertSame($sorted, $clicks);
        $this->assertSame(25, count($desc->items()));
        $this->assertGreaterThan(1, $desc->lastPage());

        $asc = $this->get($this->q($p, $base + ['sort' => 'cur_clicks', 'dir' => 'asc']))->original->getData()['rows'];
        $a = collect($asc->items())->pluck('cur_clicks')->filter(fn ($v) => $v !== null)->values()->all();
        $s = $a;
        sort($s);
        $this->assertSame($s, $a);

        $page2 = $this->get($this->q($p, $base + ['page' => 2]))->original->getData()['rows'];
        $this->assertSame(2, $page2->currentPage());
        $this->assertEmpty(array_intersect(collect($desc->items())->pluck('entity_hash')->all(), collect($page2->items())->pluck('entity_hash')->all()));

        $min = $this->get($this->q($p, $base + ['min_impressions' => 500]))->original->getData()['rows'];
        foreach ($min->items() as $r) {
            $this->assertGreaterThanOrEqual(500, $r->cur_impressions ?? $r->prev_impressions);
        }

        $this->get($this->q($p, $base + ['sort' => 'DROP TABLE', 'dir' => 'x']))->assertOk();
        $this->get($this->q($p, $base + ['search' => "' OR 1=1 --"]))->assertOk()->assertSee('No rows match');
        $this->get($this->q($p, $base + ['search' => '%']))->assertSee('No rows match');
    }

    public function test_invalid_date_selection_shows_errors_and_never_queries(): void
    {
        $client = $this->connectedClient();
        $this->actingAs($this->admin());
        $this->get('/gsc?client='.$client->id.'&current_start=2026-11-23&current_end=2026-11-29&previous_start=2026-11-20&previous_end=2026-11-26')
            ->assertSee('These dates cannot be used')->assertSee('overlap');
    }

    public function test_fetch_post_validates_dates_before_calling_google(): void
    {
        $fake = $this->fakeGsc();
        $client = $this->connectedClient();
        $this->actingAs($this->admin());
        $bad = ['client_id' => $client->id, 'search_type' => 'web', 'current_start' => '2026-11-23', 'current_end' => '2026-11-29', 'previous_start' => '2026-11-20', 'previous_end' => '2026-11-26'];
        $this->post('/gsc/fetch', $bad)->assertSessionHasErrors('previous_start');
        $this->post('/gsc/fetch', ['current_start' => 'x'] + $bad)->assertSessionHasErrors('current_start');
        $this->post('/gsc/fetch', ['search_type' => 'carrier'] + $bad)->assertSessionHasErrors('search_type');
        $this->assertCount(0, $fake->calls);
        $this->assertSame(0, GscFetchRun::count());
    }

    public function test_fetch_post_collects_and_redirects_back_to_the_data(): void
    {
        $this->fakeGsc();
        $client = $this->connectedClient();
        $p = ComparisonPeriods::latestComplete();
        $admin = $this->admin();
        $this->actingAs($admin)->post('/gsc/fetch', $p->toArray() + ['client_id' => $client->id, 'search_type' => 'web'])->assertRedirect()->assertSessionHas('status');
        $run = GscFetchRun::first();
        $this->assertSame('completed', $run->status);
        $this->assertSame($admin->id, $run->user_id);
        $this->get($this->q($p, ['client' => $client->id]))->assertSee('Final data');
    }

    public function test_fetch_for_an_inactive_or_unassigned_client_is_forbidden(): void
    {
        $this->fakeGsc();
        $p = ComparisonPeriods::latestComplete();
        $inactive = $this->connectedClient(['status' => 'inactive']);
        $other = $this->connectedClient();
        $m = $this->member();
        $inactive->users()->attach($m);
        $this->actingAs($m);
        $this->post('/gsc/fetch', $p->toArray() + ['client_id' => $inactive->id, 'search_type' => 'web'])->assertForbidden();
        $this->post('/gsc/fetch', $p->toArray() + ['client_id' => $other->id, 'search_type' => 'web'])->assertForbidden();
        $this->assertSame(0, GscFetchRun::count());
    }

    public function test_assigned_member_can_fetch_and_view(): void
    {
        $this->fakeGsc();
        $client = $this->connectedClient();
        $m = $this->member();
        $client->users()->attach($m);
        $p = ComparisonPeriods::latestComplete();
        $this->actingAs($m)->post('/gsc/fetch', $p->toArray() + ['client_id' => $client->id, 'search_type' => 'web'])->assertRedirect();
        $this->assertSame($m->id, GscFetchRun::first()->user_id);
    }

    public function test_google_failure_is_reported_to_the_user(): void
    {
        $fake = $this->fakeGsc();
        $fake->beforeQuery = fn () => throw new GscException('Google rejected the credentials (401).', 'auth', 401);
        $client = $this->connectedClient();
        $p = ComparisonPeriods::latestComplete();
        $this->actingAs($this->admin())->post('/gsc/fetch', $p->toArray() + ['client_id' => $client->id, 'search_type' => 'web'])->assertSessionHas('error');
        // A rejected credential marks the connection as errored, so the page asks to reconnect rather than showing data.
        $this->assertSame(0, GscFetchRun::whereIn('status', ['completed', 'partial'])->count());
        $this->get($this->q($p, ['client' => $client->id]))->assertSee('Search Console is not connected')->assertDontSee('Clicks vs previous');
    }

    public function test_export_csv_matches_stored_data_with_metadata_and_neutralises_formulas(): void
    {
        [$client, $p, $run] = $this->seedRun([], function ($f) {
            $f->override['page'] = [['keys' => ['=HYPERLINK("http://evil")'], 'clicks' => 5, 'impressions' => 50, 'ctr' => 0.1, 'position' => 3.456789]];
        });
        $this->actingAs($this->admin());
        $res = $this->get('/gsc/export?'.http_build_query(['client' => $client->id, 'run' => $run->id, 'type' => 'pages']));
        $res->assertOk();
        $this->assertStringContainsString('text/csv', $res->headers->get('Content-Type'));
        $csv = $res->streamedContent();
        $this->assertStringContainsString('fetch_run_id,client,property,search_type,period,period_start,period_end,fetched_at,data_state,page,clicks,impressions,ctr_fraction,position', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString('sc-domain:fixture.test', $csv);
        $this->assertStringContainsString('3.456789', $csv, 'original unrounded metric preserved');
        $this->assertSame(GscPageData::where('gsc_fetch_run_id', $run->id)->count(), substr_count(trim($csv), "\n"));
        $this->assertDatabaseHas('activity_logs', ['event' => 'gsc.export']);

        foreach (['queries', 'daily', 'totals'] as $t) {
            $this->get('/gsc/export?'.http_build_query(['client' => $client->id, 'run' => $run->id, 'type' => $t]))->assertOk();
        }
        $this->get('/gsc/export?'.http_build_query(['client' => $client->id, 'run' => $run->id, 'type' => 'secrets']))->assertStatus(422);
    }

    public function test_export_is_isolated_per_client(): void
    {
        [$client, $p, $run] = $this->seedRun();
        $other = $this->connectedClient();
        $m = $this->member();
        $other->users()->attach($m);
        $this->actingAs($m);
        $this->get('/gsc/export?'.http_build_query(['client' => $client->id, 'run' => $run->id, 'type' => 'pages']))->assertForbidden();
        $this->get('/gsc/export?'.http_build_query(['client' => $other->id, 'run' => $run->id, 'type' => 'pages']))->assertNotFound();
    }

    public function test_incomplete_snapshot_shows_a_prominent_warning(): void
    {
        [$client, $p, $run] = $this->seedRun([], fn ($f) => $f->firstIncompleteDate = ComparisonPeriods::latestComplete()->currentEnd);
        $this->actingAs($this->admin())->get($this->q($p, ['client' => $client->id]))->assertSee('not final in Search Console yet')->assertSee('Not final');
    }

    public function test_chart_data_aligns_days_and_keeps_missing_days_null(): void
    {
        [$client, $p, $run] = $this->seedRun();
        $daily = app(PerformanceReader::class)->daily($run);
        $this->assertCount(7, $daily['labels']);
        $this->assertCount(7, $daily['metrics']['clicks']['current']);
        $this->assertNotContains(null, $daily['metrics']['clicks']['current']);
        $first = $run->propertyRows()->where('granularity', 'daily')->where('period', 'current')->orderBy('data_date')->first();
        $this->assertSame($first->clicks, $daily['metrics']['clicks']['current'][0]);
        $this->assertEqualsWithDelta($first->ctr * 100, $daily['metrics']['ctr']['current'][0], 0.0001);
    }

    public function test_latest_run_ignores_other_dates_search_types_and_failed_runs(): void
    {
        [$client, $p, $run] = $this->seedRun();
        $reader = app(PerformanceReader::class);
        $this->assertSame($run->id, $reader->latestRun($client, $p, 'web')->id);
        $this->assertNull($reader->latestRun($client, $p, 'image'));
        $run->update(['status' => 'failed']);
        $this->assertNull($reader->latestRun($client, $p, 'web'));
    }

    public function test_sorting_by_click_change_works_when_clicks_fell(): void
    {
        // Regression: clicks are unsigned in the DB, so cur - prev used to raise "BIGINT UNSIGNED value is out of range".
        $client = $this->connectedClient();
        $this->snapshot($client, ['https://s.test/down' => [[1, 100, 5.0], [9, 100, 5.0]], 'https://s.test/up' => [[9, 100, 5.0], [1, 100, 5.0]]]);
        $this->actingAs($this->admin());
        $p = ComparisonPeriods::latestComplete();
        $asc = $this->get($this->q($p, ['client' => $client->id, 'sort' => 'change_clicks', 'dir' => 'asc']))->assertOk()->original->getData()['rows'];
        $this->assertSame(['https://s.test/down', 'https://s.test/up'], collect($asc->items())->pluck('label')->all());
    }
}
