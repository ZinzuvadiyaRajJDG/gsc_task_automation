<?php

namespace App\Services\Gsc;

use App\Exceptions\GscException;
use App\Models\Client;
use App\Models\GscConnection;
use App\Models\GscFetchRun;
use App\Models\GscPageData;
use App\Models\GscPropertyData;
use App\Models\GscQueryData;
use App\Models\User;
use App\Services\ActivityLogger;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Collects Search Analytics evidence for two periods and stores it, unmodified, as an immutable
 * snapshot (one gsc_fetch_runs row). Never fabricates values: a dataset that failed or returned no
 * rows is recorded as a data gap, never as zeros.
 */
class GscCollector
{
    public const DATASETS = ['total', 'daily', 'pages', 'queries'];

    public function __construct(
        private GscTransport $transport,
        private DateRangeValidator $validator,
        private ActivityLogger $log,
    ) {}

    /**
     * @throws GscException when the connection is unusable or a run is already in progress
     * @throws InvalidArgumentException when the date ranges are invalid
     */
    public function collect(
        Client $client,
        ComparisonPeriods $periods,
        string $searchType = 'web',
        ?User $user = null,
        string $trigger = 'manual',
        bool $includeQueryPages = false,
    ): GscFetchRun {
        if ($errors = $this->validator->errors($periods)) {
            throw new InvalidArgumentException(implode(' ', $errors));
        }
        if (! in_array($searchType, config('gsc.search_types'), true)) {
            throw new InvalidArgumentException('Unsupported search type.');
        }

        $connection = $client->gscConnection;
        if (! $connection || ! $connection->isConnected()) {
            throw new GscException('Google Search Console is not connected for this client.', 'config');
        }
        $property = $connection->property_identifier;

        $key = sha1(implode('|', [$client->id, $property, $searchType, $periods->key()]));
        $this->releaseStaleLock($key);

        $datasets = self::DATASETS;
        if ($includeQueryPages) {
            $datasets[] = 'query_pages';
        }

        try {
            $run = GscFetchRun::create([
                'client_id' => $client->id,
                'gsc_connection_id' => $connection->id,
                'user_id' => $user?->id,
                'trigger' => $trigger,
                'property_identifier' => $property,
                'search_type' => $searchType,
                'current_start' => $periods->currentStart,
                'current_end' => $periods->currentEnd,
                'previous_start' => $periods->previousStart,
                'previous_end' => $periods->previousEnd,
                'status' => GscFetchRun::STATUS_RUNNING,
                'active_key' => $key,
                'data_state' => 'all',
                'request_config' => [
                    'api' => 'searchanalytics.query', 'dimensions_per_dataset' => $this->dimensionMap(), 'datasets' => $datasets,
                    'aggregation' => 'auto', 'data_state' => 'all', 'search_type' => $searchType,
                    'page_size' => config('gsc.page_size'), 'max_rows_per_dataset' => config('gsc.max_rows_per_dataset'),
                    'reporting_timezone' => config('gsc.reporting_timezone'),
                ],
                'started_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw new GscException('A fetch for this client, property and date range is already running.', 'invalid');
        }

        $this->log->log('gsc.fetch_started', 'info', 'Search Console fetch started', ['run_id' => $run->id, 'periods' => $periods->toArray(), 'search_type' => $searchType], $client, $run, $user?->id);

        $stats = [];
        $gaps = [];
        $firstIncomplete = null;
        $fatal = null;
        $sums = [];

        try {
            foreach ($periods->windows() as $role => [$start, $end]) {
                foreach ($datasets as $dataset) {
                    try {
                        $res = $this->fetchDataset($connection, $property, $dataset, $start, $end, $searchType);
                    } catch (GscException $e) {
                        if ($e->isAuthProblem()) {
                            $fatal = $e;
                            break 2;
                        }
                        $gaps[] = ['type' => 'dataset_failed', 'dataset' => $dataset, 'period' => $role, 'message' => $e->getMessage()];
                        $stats["{$role}.{$dataset}"] = ['rows' => 0, 'requests' => 0, 'failed' => true];

                        continue;
                    }

                    $stored = $this->persist($run, $client, $property, $searchType, $role, $start, $end, $dataset, $res['rows'], $res['first_incomplete_date']);
                    $stats["{$role}.{$dataset}"] = ['rows' => $stored, 'requests' => $res['requests'], 'truncated' => $res['truncated'], 'aggregation' => $res['aggregation']];

                    if ($res['truncated']) {
                        $gaps[] = ['type' => 'truncated', 'dataset' => $dataset, 'period' => $role, 'message' => "Row cap of {$stored} reached; additional rows may exist in Search Console."];
                    }
                    if ($dataset === 'total' && $stored === 0) {
                        $gaps[] = ['type' => 'total_missing', 'dataset' => 'total', 'period' => $role, 'message' => 'The API returned no property-level row for this period. This is "no data returned", not a confirmed zero.'];
                    }
                    if ($dataset === 'daily') {
                        $firstIncomplete = $this->earliest($firstIncomplete, $res['first_incomplete_date']);
                        $present = collect($res['rows'])->pluck('keys.0')->all();
                        $missing = $this->missingDays($start, $end, $present);
                        if ($missing) {
                            $gaps[] = ['type' => 'days_without_rows', 'dataset' => 'daily', 'period' => $role, 'dates' => $missing, 'message' => count($missing).' day(s) have no row in the API response (no data returned; not treated as zero).'];
                        }
                    }
                    if (in_array($dataset, ['total', 'pages', 'queries'], true)) {
                        $sums[$role][$dataset] = ['clicks' => array_sum(array_column($res['rows'], 'clicks')), 'impressions' => array_sum(array_column($res['rows'], 'impressions'))];
                    }
                }
            }
        } catch (\Throwable $e) {
            $fatal = $e instanceof GscException ? $e : new GscException('Unexpected error: '.mb_substr($e->getMessage(), 0, 300), 'transient', null, $e);
        }

        foreach (['current', 'previous'] as $role) {
            $t = $sums[$role]['total']['clicks'] ?? null;
            $q = $sums[$role]['queries']['clicks'] ?? null;
            if ($t && $q !== null && $q < $t) {
                $pct = round($q / $t * 100, 1);
                $gaps[] = ['type' => 'anonymized_queries', 'dataset' => 'queries', 'period' => $role, 'message' => "Query rows account for {$pct}% of property clicks; the remainder is anonymised or not returned by Search Console."];
            }
        }

        $completeness = $this->completeness($periods, $firstIncomplete);
        if (! $completeness['is_complete']) {
            $gaps[] = ['type' => 'incomplete_period', 'dataset' => 'all', 'period' => 'both', 'message' => 'One or more selected dates are not yet final in Search Console. Do not finalise findings on this data.'];
        }

        $status = match (true) {
            $fatal !== null => GscFetchRun::STATUS_FAILED,
            collect($stats)->every(fn ($s) => ! empty($s['failed'])) && $stats !== [] => GscFetchRun::STATUS_FAILED,
            collect($gaps)->contains(fn ($g) => $g['type'] === 'dataset_failed') => GscFetchRun::STATUS_PARTIAL,
            default => GscFetchRun::STATUS_COMPLETED,
        };

        $run->update([
            'status' => $status,
            'active_key' => null,
            'completeness' => $completeness,
            'data_gaps' => $gaps,
            'stats' => $stats + ['coverage' => $sums] + ($fatal ? ['failure_kind' => $fatal->kind] : []),
            'error_message' => $fatal ? mb_substr($fatal->getMessage(), 0, 1000) : null,
            'finished_at' => now(),
        ]);

        // Only credential/permission problems say something about THIS client's connection. A missing app-wide
        // credential ('config') fails the run but must not flip every client's connection to "error".
        if ($fatal && in_array($fatal->kind, ['auth', 'permission'], true)) {
            $connection->update([
                'status' => $fatal->kind === 'auth' ? GscConnection::STATUS_REVOKED : GscConnection::STATUS_ERROR,
                'last_error' => mb_substr($fatal->getMessage(), 0, 500),
                'last_test_ok' => false, 'last_tested_at' => now(),
            ]);
        }

        if ($run->hasUsableData()) {
            $client->forceFill(['last_data_fetch_at' => now()])->save();
        }

        $this->log->log(
            'gsc.fetch_finished',
            $run->hasUsableData() ? 'success' : 'failure',
            "Search Console fetch {$status}",
            ['run_id' => $run->id, 'status' => $status, 'gaps' => count($gaps), 'error' => $run->error_message],
            $client, $run, $user?->id,
        );

        return $run->refresh();
    }

    /** @return array<string,array<int,string>> */
    private function dimensionMap(): array
    {
        return ['total' => [], 'daily' => ['date'], 'pages' => ['page'], 'queries' => ['query'], 'query_pages' => ['query', 'page']];
    }

    /**
     * @return array{rows:array<int,array>,requests:int,truncated:bool,first_incomplete_date:?string,aggregation:?string}
     */
    private function fetchDataset(GscConnection $connection, string $property, string $dataset, string $start, string $end, string $searchType): array
    {
        $dimensions = $this->dimensionMap()[$dataset];
        $cap = match ($dataset) {
            'total' => 1,
            'daily' => 400,
            default => (int) config('gsc.max_rows_per_dataset'),
        };
        $pageSize = (int) config('gsc.page_size');

        $rows = [];
        $startRow = 0;
        $requests = 0;
        $truncated = false;
        $first = null;
        $aggregation = null;

        while (true) {
            $limit = max(1, min($pageSize, $cap - count($rows)));
            $res = $this->withRetry(fn () => $this->transport->query($connection, $property, [
                'startDate' => $start, 'endDate' => $end, 'dimensions' => $dimensions, 'type' => $searchType,
                'rowLimit' => $limit, 'startRow' => $startRow, 'dataState' => 'all',
            ]));
            $requests++;
            $first = $this->earliest($first, $res['first_incomplete_date'] ?? null);
            $aggregation ??= $res['aggregation'] ?? null;
            $got = count($res['rows']);
            array_push($rows, ...$res['rows']);

            if ($got < $limit || $dataset === 'total') {
                break; // last page
            }
            $startRow += $got;
            if (count($rows) >= $cap) {
                $truncated = $dataset !== 'daily';
                break;
            }
        }

        return ['rows' => $rows, 'requests' => $requests, 'truncated' => $truncated, 'first_incomplete_date' => $first, 'aggregation' => $aggregation];
    }

    /** Retry quota/transient errors with bounded backoff; auth/permission/invalid errors fail immediately. */
    private function withRetry(callable $fn): array
    {
        $backoff = array_values(config('gsc.retry_backoff_ms', []));
        for ($attempt = 0; ; $attempt++) {
            try {
                return $fn();
            } catch (GscException $e) {
                if (! $e->isRetryable() || ! isset($backoff[$attempt])) {
                    throw $e;
                }
                if ($backoff[$attempt] > 0) {
                    usleep($backoff[$attempt] * 1000);
                }
            }
        }
    }

    private function persist(GscFetchRun $run, Client $client, string $property, string $searchType, string $role, string $start, string $end, string $dataset, array $rows, ?string $firstIncomplete): int
    {
        $qp = $dataset === 'query_pages';
        if ($qp) {
            $dataset = 'queries';
        }
        $now = now();
        $base = [
            'client_id' => $client->id, 'gsc_fetch_run_id' => $run->id, 'property_identifier' => $property,
            'search_type' => $searchType, 'fetched_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ];
        $metrics = fn (array $r) => ['clicks' => $r['clicks'], 'impressions' => $r['impressions'], 'ctr' => $r['ctr'], 'position' => $r['position']];

        $batch = [];
        $total = 0;
        $flush = function () use (&$batch, &$total, $dataset) {
            if (! $batch) {
                return;
            }
            $model = match ($dataset) {
                'total', 'daily' => GscPropertyData::class,
                'pages' => GscPageData::class,
                'queries' => GscQueryData::class,
            };
            $unique = match ($dataset) {
                'total', 'daily' => ['gsc_fetch_run_id', 'period', 'granularity', 'row_key'],
                'pages' => ['gsc_fetch_run_id', 'period', 'page_hash'],
                'queries' => ['gsc_fetch_run_id', 'period', 'query_hash', 'page_hash'],
            };
            // upsert => re-importing the same rows inside one run can never create duplicates.
            $model::upsert($batch, $unique, ['clicks', 'impressions', 'ctr', 'position', 'updated_at']);
            $total += count($batch);
            $batch = [];
        };

        DB::transaction(function () use ($rows, $dataset, $role, $start, $end, $base, $metrics, $firstIncomplete, &$batch, $flush, $qp) {
            foreach ($rows as $r) {
                $k = $r['keys'];
                $row = $base + ['period' => $role] + $metrics($r);
                switch ($dataset) {
                    case 'total':
                        $row += ['granularity' => 'total', 'row_key' => 'total', 'data_date' => null, 'start_date' => $start, 'end_date' => $end, 'is_incomplete' => false];
                        break;
                    case 'daily':
                        $date = $k[0];
                        $row += ['granularity' => 'daily', 'row_key' => $date, 'data_date' => $date, 'start_date' => $start, 'end_date' => $end,
                            'is_incomplete' => $firstIncomplete !== null && $date >= $firstIncomplete];
                        break;
                    case 'pages':
                        $row += ['start_date' => $start, 'end_date' => $end, 'page' => $k[0], 'page_hash' => sha1($k[0])];
                        break;
                    case 'queries':
                        $row += ['start_date' => $start, 'end_date' => $end, 'query' => $k[0], 'query_hash' => sha1($k[0]),
                            'page' => $qp ? ($k[1] ?? null) : null, 'page_hash' => $qp ? sha1($k[1] ?? '') : ''];
                        break;
                }
                $batch[] = $row;
                if (count($batch) >= 500) {
                    $flush();
                }
            }
            $flush();
        });

        return $total;
    }

    private function completeness(ComparisonPeriods $p, ?string $firstIncomplete): array
    {
        $final = DateRangeValidator::latestFinalDate()->toDateString();
        $ok = fn (string $end) => $end <= $final && ($firstIncomplete === null || $firstIncomplete > $end);
        $cur = $ok($p->currentEnd);
        $prev = $ok($p->previousEnd);

        return [
            'first_incomplete_date' => $firstIncomplete,
            'latest_final_date' => $final,
            'current_complete' => $cur,
            'previous_complete' => $prev,
            'is_complete' => $cur && $prev,
        ];
    }

    private function earliest(?string $a, ?string $b): ?string
    {
        return match (true) {
            $a === null => $b,
            $b === null => $a,
            default => min($a, $b),
        };
    }

    /** @return array<int,string> */
    private function missingDays(string $start, string $end, array $present): array
    {
        $missing = [];
        for ($d = CarbonImmutable::parse($start); $d->lte(CarbonImmutable::parse($end)); $d = $d->addDay()) {
            if (! in_array($d->toDateString(), $present, true)) {
                $missing[] = $d->toDateString();
            }
        }

        return $missing;
    }

    private function releaseStaleLock(string $key): void
    {
        GscFetchRun::where('active_key', $key)
            ->where('started_at', '<', now()->subMinutes((int) config('gsc.stale_run_minutes')))
            ->update(['status' => GscFetchRun::STATUS_FAILED, 'active_key' => null, 'finished_at' => now(), 'error_message' => 'Interrupted run: stale execution lock released.']);
    }
}
