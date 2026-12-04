<?php

namespace Tests\Feature;

use App\Exceptions\GscException;
use App\Models\GscFetchRun;
use App\Models\GscPageData;
use App\Models\GscPropertyData;
use App\Models\GscQueryData;
use App\Services\Gsc\ComparisonPeriods;
use App\Services\Gsc\GscCollector;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** All tests here use a TEST DOUBLE transport: they prove our logic, not live Google access. */
class GscCollectorTest extends TestCase
{
    use RefreshDatabase;

    private function periods(): ComparisonPeriods
    {
        // Always valid relative to "now" in the container.
        return ComparisonPeriods::latestComplete();
    }

    private function collector(): GscCollector
    {
        return app(GscCollector::class);
    }

    public function test_collects_all_datasets_for_both_periods_and_stores_original_values(): void
    {
        $fake = $this->fakeGsc();
        $client = $this->connectedClient();
        $p = $this->periods();

        $run = $this->collector()->collect($client, $p);

        $this->assertSame(GscFetchRun::STATUS_COMPLETED, $run->status);
        $this->assertNull($run->active_key, 'lock released');
        $this->assertNotNull($run->finished_at);
        $this->assertSame('web', $run->search_type);
        $this->assertSame('sc-domain:fixture.test', $run->property_identifier);
        $this->assertSame($p->currentStart, $run->current_start->toDateString());
        $this->assertSame('all', $run->request_config['data_state']);

        // 4 datasets x 2 periods, each a single request here.
        $this->assertCount(8, $fake->calls);
        foreach ($fake->calls as $c) {
            $this->assertSame('web', $c['type']);
            $this->assertSame('sc-domain:fixture.test', $c['property']);
        }

        $totals = GscPropertyData::where('gsc_fetch_run_id', $run->id)->where('granularity', 'total')->get();
        $this->assertCount(2, $totals);
        $daily = GscPropertyData::where('gsc_fetch_run_id', $run->id)->where('granularity', 'daily')->get();
        $this->assertCount(14, $daily);

        // Stored value == value returned by the (test-double) API, unrounded.
        $cur = $totals->firstWhere('period', 'current');
        $expect = $fake->override ? null : array_sum(array_column($fake->query($client->gscConnection, 'x', ['startDate' => $p->currentStart, 'endDate' => $p->currentEnd, 'dimensions' => ['date'], 'rowLimit' => 100, 'startRow' => 0, 'type' => 'web', 'dataState' => 'all'])['rows'], 'clicks'));
        $this->assertSame($expect, $cur->clicks);
        $this->assertEqualsWithDelta($cur->clicks / $cur->impressions, $cur->ctr, 1e-12);

        $this->assertGreaterThan(0, GscPageData::where('gsc_fetch_run_id', $run->id)->count());
        $this->assertGreaterThan(0, GscQueryData::where('gsc_fetch_run_id', $run->id)->count());
        $this->assertNotNull($client->fresh()->last_data_fetch_at);
        $this->assertDatabaseHas('activity_logs', ['event' => 'gsc.fetch_finished', 'status' => 'success', 'client_id' => $client->id]);
    }

    public function test_every_stored_row_carries_client_property_dates_search_type_run_and_fetch_time(): void
    {
        $this->fakeGsc();
        $client = $this->connectedClient();
        $run = $this->collector()->collect($client, $this->periods(), 'web');
        $row = GscPageData::where('gsc_fetch_run_id', $run->id)->where('period', 'previous')->first();
        $this->assertSame($client->id, $row->client_id);
        $this->assertSame('sc-domain:fixture.test', $row->property_identifier);
        $this->assertSame('web', $row->search_type);
        $this->assertSame($run->previous_start->toDateString(), $row->start_date->toDateString());
        $this->assertSame($run->previous_end->toDateString(), $row->end_date->toDateString());
        $this->assertNotNull($row->fetched_at);
        $this->assertSame(40, strlen($row->page_hash));
    }

    public function test_pagination_collects_every_page_of_rows(): void
    {
        $fake = $this->fakeGsc();
        $fake->pageCount = 130;
        config(['gsc.page_size' => 50, 'gsc.max_rows_per_dataset' => 1000]);
        $run = $this->collector()->collect($this->connectedClient(), $this->periods());
        $this->assertCount(3, $fake->callsFor('page')[0] ? array_slice($fake->callsFor('page'), 0, 3) : []);
        $stored = GscPageData::where('gsc_fetch_run_id', $run->id)->where('period', 'current')->count();
        $this->assertGreaterThan(100, $stored);
        $this->assertSame($stored, GscPageData::where('gsc_fetch_run_id', $run->id)->where('period', 'current')->distinct()->count('page_hash'));
        $this->assertSame([0, 50, 100], array_column(array_slice($fake->callsFor('page'), 0, 3), 'startRow'));
        $this->assertEmpty(array_filter($run->data_gaps ?? [], fn ($g) => $g['type'] === 'truncated'));
    }

    public function test_truncation_is_recorded_as_a_gap_not_hidden(): void
    {
        $fake = $this->fakeGsc();
        $fake->pageCount = 100;
        config(['gsc.page_size' => 25, 'gsc.max_rows_per_dataset' => 50]);
        $run = $this->collector()->collect($this->connectedClient(), $this->periods());
        $gaps = collect($run->data_gaps)->where('type', 'truncated');
        $this->assertTrue($gaps->contains(fn ($g) => $g['dataset'] === 'pages'));
        $this->assertSame(50, GscPageData::where('gsc_fetch_run_id', $run->id)->where('period', 'current')->count());
        $this->assertTrue($run->stats['current.pages']['truncated']);
    }

    public function test_query_rows_covering_less_than_total_are_flagged_as_anonymised_coverage(): void
    {
        $this->fakeGsc();
        $run = $this->collector()->collect($this->connectedClient(), $this->periods());
        $gap = collect($run->data_gaps)->firstWhere('type', 'anonymized_queries');
        $this->assertNotNull($gap);
        $this->assertStringContainsString('anonymised', $gap['message']);
        $this->assertArrayHasKey('coverage', $run->stats);
    }

    public function test_empty_property_total_is_a_gap_not_a_confirmed_zero(): void
    {
        $fake = $this->fakeGsc();
        $fake->emptyTotals = true;
        $run = $this->collector()->collect($this->connectedClient(), $this->periods());
        $this->assertSame(0, GscPropertyData::where('gsc_fetch_run_id', $run->id)->where('granularity', 'total')->count(), 'no fabricated zero row');
        $this->assertTrue(collect($run->data_gaps)->contains(fn ($g) => $g['type'] === 'total_missing'));
    }

    public function test_days_without_rows_are_reported_not_zero_filled(): void
    {
        $fake = $this->fakeGsc();
        $p = $this->periods();
        $all = (new \Tests\Support\FakeGscTransport)->query($this->connectedClient()->gscConnection, 'x', ['startDate' => $p->currentStart, 'endDate' => $p->currentEnd, 'dimensions' => ['date'], 'rowLimit' => 100, 'startRow' => 0, 'type' => 'web', 'dataState' => 'all'])['rows'];
        $fake->override['date'] = array_slice($all, 0, 5); // 2 days missing in BOTH periods (same rows returned)
        $client = $this->connectedClient();
        $run = $this->collector()->collect($client, $p);
        $gap = collect($run->data_gaps)->firstWhere('type', 'days_without_rows');
        $this->assertNotNull($gap);
        $this->assertGreaterThanOrEqual(1, count($gap['dates']));
        $this->assertSame(5, GscPropertyData::where('gsc_fetch_run_id', $run->id)->where('granularity', 'daily')->where('period', 'current')->count());
    }

    public function test_incomplete_data_is_detected_from_api_metadata(): void
    {
        $fake = $this->fakeGsc();
        $p = $this->periods();
        $fake->firstIncompleteDate = CarbonImmutable::parse($p->currentEnd)->subDays(2)->toDateString();
        $run = $this->collector()->collect($this->connectedClient(), $p);
        $this->assertFalse($run->completeness['is_complete']);
        $this->assertFalse($run->completeness['current_complete']);
        $this->assertTrue($run->completeness['previous_complete']);
        $this->assertSame(3, GscPropertyData::where('gsc_fetch_run_id', $run->id)->where('is_incomplete', true)->count());
        $this->assertTrue(collect($run->data_gaps)->contains(fn ($g) => $g['type'] === 'incomplete_period'));
    }

    public function test_complete_data_is_flagged_complete(): void
    {
        $this->fakeGsc();
        $run = $this->collector()->collect($this->connectedClient(), $this->periods());
        $this->assertTrue($run->completeness['is_complete']);
        $this->assertSame(0, GscPropertyData::where('gsc_fetch_run_id', $run->id)->where('is_incomplete', true)->count());
    }

    public function test_one_failed_dataset_makes_the_run_partial_and_keeps_other_data(): void
    {
        $fake = $this->fakeGsc();
        $fake->beforeQuery = function (array $body) {
            if ($body['dimensions'] === ['query']) {
                throw new GscException('boom', 'invalid', 400);
            }
        };
        $run = $this->collector()->collect($client = $this->connectedClient(), $this->periods());
        $this->assertSame(GscFetchRun::STATUS_PARTIAL, $run->status);
        $this->assertSame(0, GscQueryData::where('gsc_fetch_run_id', $run->id)->count());
        $this->assertGreaterThan(0, GscPageData::where('gsc_fetch_run_id', $run->id)->count());
        $this->assertTrue(collect($run->data_gaps)->contains(fn ($g) => $g['type'] === 'dataset_failed' && $g['dataset'] === 'queries'));
        $this->assertNotNull($client->fresh()->last_data_fetch_at, 'partial data is still usable evidence');
    }

    public function test_transient_errors_are_retried_with_bounded_backoff(): void
    {
        $fake = $this->fakeGsc();
        $failures = 0;
        $fake->beforeQuery = function (array $body) use (&$failures) {
            if ($body['dimensions'] === [] && $failures < 2) {
                $failures++;
                throw new GscException('rate', 'quota', 429);
            }
        };
        $run = $this->collector()->collect($this->connectedClient(), $this->periods());
        $this->assertSame(GscFetchRun::STATUS_COMPLETED, $run->status);
        $this->assertSame(2, $failures);
    }

    public function test_retries_are_bounded_then_recorded_as_a_gap(): void
    {
        $fake = $this->fakeGsc();
        $fake->beforeQuery = function (array $body) {
            if ($body['dimensions'] === []) {
                throw new GscException('rate', 'quota', 429);
            }
        };
        $run = $this->collector()->collect($this->connectedClient(), $this->periods());
        $this->assertSame(GscFetchRun::STATUS_PARTIAL, $run->status);
        $this->assertCount(3 * 2, $fake->callsFor(''), '1 attempt + 2 retries, for each of 2 periods');
    }

    public function test_permanent_auth_failure_fails_the_run_marks_connection_and_is_not_retried(): void
    {
        $fake = $this->fakeGsc();
        $fake->beforeQuery = fn () => throw new GscException('Google rejected the credentials (401).', 'auth', 401);
        $client = $this->connectedClient();
        $run = $this->collector()->collect($client, $this->periods());
        $this->assertSame(GscFetchRun::STATUS_FAILED, $run->status);
        $this->assertCount(1, $fake->calls, 'no retry on permanent credential failure');
        $this->assertSame('revoked', $client->gscConnection->fresh()->status);
        $this->assertFalse($client->gscConnection->fresh()->last_test_ok);
        $this->assertNull($client->fresh()->last_data_fetch_at);
        $this->assertDatabaseHas('activity_logs', ['event' => 'gsc.fetch_finished', 'status' => 'failure']);
    }

    public function test_permission_failure_marks_connection_error(): void
    {
        $fake = $this->fakeGsc();
        $fake->beforeQuery = fn () => throw new GscException('Permission denied', 'permission', 403);
        $client = $this->connectedClient();
        $run = $this->collector()->collect($client, $this->periods());
        $this->assertSame('failed', $run->status);
        $this->assertSame('error', $client->gscConnection->fresh()->status);
    }

    public function test_concurrent_run_for_same_client_dates_is_blocked_by_the_persisted_lock(): void
    {
        $this->fakeGsc();
        $client = $this->connectedClient();
        $p = $this->periods();
        $key = sha1(implode('|', [$client->id, 'sc-domain:fixture.test', 'web', $p->key()]));
        GscFetchRun::create(['client_id' => $client->id, 'property_identifier' => 'sc-domain:fixture.test', 'search_type' => 'web', 'current_start' => $p->currentStart, 'current_end' => $p->currentEnd, 'previous_start' => $p->previousStart, 'previous_end' => $p->previousEnd, 'status' => 'running', 'active_key' => $key, 'started_at' => now()]);

        $this->expectException(GscException::class);
        $this->expectExceptionMessage('already running');
        $this->collector()->collect($client, $p);
    }

    public function test_stale_lock_from_an_interrupted_run_is_released(): void
    {
        $this->fakeGsc();
        $client = $this->connectedClient();
        $p = $this->periods();
        $key = sha1(implode('|', [$client->id, 'sc-domain:fixture.test', 'web', $p->key()]));
        $stale = GscFetchRun::create(['client_id' => $client->id, 'property_identifier' => 'sc-domain:fixture.test', 'search_type' => 'web', 'current_start' => $p->currentStart, 'current_end' => $p->currentEnd, 'previous_start' => $p->previousStart, 'previous_end' => $p->previousEnd, 'status' => 'running', 'active_key' => $key, 'started_at' => now()->subHour()]);

        $run = $this->collector()->collect($client, $p);
        $this->assertSame('completed', $run->status);
        $this->assertSame('failed', $stale->fresh()->status);
        $this->assertNull($stale->fresh()->active_key);
    }

    public function test_refetch_creates_a_new_immutable_snapshot_without_touching_the_old_one(): void
    {
        $this->fakeGsc();
        $client = $this->connectedClient();
        $a = $this->collector()->collect($client, $this->periods());
        $countAfterFirst = GscPageData::count();
        $b = $this->collector()->collect($client, $this->periods());
        $this->assertNotSame($a->id, $b->id);
        $this->assertSame($countAfterFirst * 2, GscPageData::count());
        $this->assertSame($countAfterFirst / 1, GscPageData::where('gsc_fetch_run_id', $a->id)->count());
    }

    public function test_duplicate_rows_cannot_exist_within_a_run(): void
    {
        $this->fakeGsc();
        $run = $this->collector()->collect($this->connectedClient(), $this->periods());
        $row = GscPageData::where('gsc_fetch_run_id', $run->id)->first();
        $this->expectException(QueryException::class);
        GscPageData::create($row->only(['client_id', 'gsc_fetch_run_id', 'property_identifier', 'search_type', 'period', 'start_date', 'end_date', 'page', 'page_hash', 'clicks', 'impressions', 'ctr', 'position', 'fetched_at']));
    }

    public function test_clients_are_isolated_from_each_other(): void
    {
        $this->fakeGsc();
        $a = $this->connectedClient(['name' => 'A']);
        $b = $this->connectedClient(['name' => 'B'], 'https://www.fixture.test/');
        $ra = $this->collector()->collect($a, $this->periods());
        $rb = $this->collector()->collect($b, $this->periods());
        $this->assertSame(0, GscPageData::where('gsc_fetch_run_id', $ra->id)->where('client_id', $b->id)->count());
        $this->assertSame('https://www.fixture.test/', $rb->property_identifier);
        $this->assertSame(0, GscPageData::where('client_id', $a->id)->where('property_identifier', 'https://www.fixture.test/')->count());
    }

    public function test_query_page_associations_are_stored_separately_only_when_requested(): void
    {
        $this->fakeGsc();
        $client = $this->connectedClient();
        $without = $this->collector()->collect($client, $this->periods());
        $this->assertSame(0, GscQueryData::where('gsc_fetch_run_id', $without->id)->where('page_hash', '!=', '')->count());

        $with = $this->collector()->collect($client, $this->periods(), 'web', null, 'manual', true);
        $assoc = GscQueryData::where('gsc_fetch_run_id', $with->id)->where('page_hash', '!=', '');
        $this->assertGreaterThan(0, $assoc->count());
        $this->assertNotNull($assoc->first()->page);
        $this->assertGreaterThan(0, GscQueryData::where('gsc_fetch_run_id', $with->id)->where('page_hash', '')->count(), 'query-only rows kept apart');
    }

    public function test_invalid_dates_unsupported_search_type_and_disconnected_client_are_refused(): void
    {
        $this->fakeGsc();
        $client = $this->connectedClient();
        try {
            $this->collector()->collect($client, new ComparisonPeriods('2026-11-23', '2026-11-29', '2026-11-20', '2026-11-26'));
            $this->fail('overlap accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('overlap', $e->getMessage());
        }
        try {
            $this->collector()->collect($client, $this->periods(), 'carrier-pigeon');
            $this->fail('search type accepted');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(GscException::class);
        $this->collector()->collect($this->client(), $this->periods());
    }

    public function test_nothing_is_written_when_validation_fails(): void
    {
        $this->fakeGsc();
        try {
            $this->collector()->collect($this->connectedClient(), new ComparisonPeriods('2099-01-01', '2099-01-07', '2098-12-25', '2098-12-31'));
        } catch (\InvalidArgumentException) {
        }
        $this->assertSame(0, GscFetchRun::count());
    }
}
