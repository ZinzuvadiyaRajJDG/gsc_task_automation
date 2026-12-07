<?php

namespace Tests\Support;

use App\Exceptions\GscException;
use App\Models\GscConnection;
use App\Services\Gsc\GscTransport;
use Carbon\CarbonImmutable;

/**
 * TEST DOUBLE - deterministic generated Search Analytics data. Never evidence of live GSC access.
 * Daily rows are generated first; property totals are their exact sums, while page/query rows
 * deliberately cover less than the total (like anonymised queries in the real API).
 */
class FakeGscTransport implements GscTransport
{
    /** @var array<int,array> */
    public array $calls = [];

    public array $sites = [
        ['siteUrl' => 'sc-domain:fixture.test', 'permissionLevel' => 'siteOwner'],
        ['siteUrl' => 'https://www.fixture.test/', 'permissionLevel' => 'siteFullUser'],
        ['siteUrl' => 'https://unverified.test/', 'permissionLevel' => 'siteUnverifiedUser'],
    ];

    public int $pageCount = 40;

    public int $queryCount = 60;

    public ?string $firstIncompleteDate = null;

    public bool $emptyTotals = false;

    /** @var array<string,array> dimension-key => fixed rows (overrides generation) */
    public array $override = [];

    /** @var null|callable(array,int):void invoked before each query; may throw GscException */
    public $beforeQuery = null;

    public ?GscException $listException = null;

    /** @var array<int,string> every URL passed to inspectUrl(), in order */
    public array $inspected = [];

    /** @var array<string,array> url => inspection result overrides (merged over a healthy default) */
    public array $inspections = [];

    /** @var null|callable(string,int):void invoked before each inspection; may throw GscException */
    public $beforeInspect = null;

    public function listSites(GscConnection $connection): array
    {
        if ($this->listException) {
            throw $this->listException;
        }

        return $this->sites;
    }

    public function query(GscConnection $connection, string $property, array $body): array
    {
        $this->calls[] = $body + ['property' => $property];
        if ($this->beforeQuery) {
            ($this->beforeQuery)($body, count($this->calls));
        }

        $key = implode(',', $body['dimensions']);
        $all = $this->override[$key] ?? $this->generate($key, $body);
        $rows = array_slice($all, $body['startRow'], $body['rowLimit']);

        return ['rows' => $rows, 'aggregation' => 'byProperty', 'first_incomplete_date' => $key === 'date' ? $this->firstIncompleteDate : null];
    }

    public function inspectUrl(GscConnection $connection, string $property, string $url): array
    {
        $this->inspected[] = $url;
        if ($this->beforeInspect) {
            ($this->beforeInspect)($url, count($this->inspected));
        }

        return ($this->inspections[$url] ?? []) + [
            'verdict' => 'PASS', 'coverage_state' => 'Submitted and indexed', 'indexing_state' => 'INDEXING_ALLOWED', 'robots_txt_state' => 'ALLOWED',
            'page_fetch_state' => 'SUCCESSFUL', 'last_crawl_time' => now()->subDay()->toIso8601String(), 'google_canonical' => $url, 'user_canonical' => $url,
            'rich_verdict' => null, 'rich_items' => [],
        ];
    }

    public function callsFor(string $dims): array
    {
        return array_values(array_filter($this->calls, fn ($c) => implode(',', $c['dimensions']) === $dims));
    }

    private function generate(string $key, array $body): array
    {
        $dailyRows = $this->daily($body['startDate'], $body['endDate']);
        if ($key === 'date') {
            return $dailyRows;
        }
        if ($key === '') {
            if ($this->emptyTotals) {
                return [];
            }
            $clicks = array_sum(array_column($dailyRows, 'clicks'));
            $impr = array_sum(array_column($dailyRows, 'impressions'));
            $pos = $impr ? array_sum(array_map(fn ($r) => $r['position'] * $r['impressions'], $dailyRows)) / $impr : 0;

            return [['keys' => [], 'clicks' => $clicks, 'impressions' => $impr, 'ctr' => $impr ? $clicks / $impr : 0.0, 'position' => $pos]];
        }

        $isPage = $key === 'page';
        $count = $isPage ? $this->pageCount : $this->queryCount;
        $seed = crc32($body['startDate']);
        $rows = [];
        for ($i = 1; $i <= $count; $i++) {
            // Every 11th row exists in only one period (deterministic: first window requested = current) to exercise "new"/"missing" handling.
            $present = $i % 11 !== 0 || (($i % 22 === 0) === $this->isCurrentSeed($body));
            if (! $present) {
                continue;
            }
            $impr = 20 + (($i * 37 + $seed) % 900);
            $clicks = (int) floor($impr * (0.01 + (($i * 13 + $seed) % 90) / 1000));
            $pos = 1 + (($i * 7 + $seed) % 400) / 10;
            $label = $isPage ? "https://fixture.test/page-{$i}/" : "fixture query {$i}";
            $keys = $key === 'query,page' ? ["fixture query {$i}", 'https://fixture.test/page-'.(($i % 10) + 1).'/'] : [$label];
            $rows[] = ['keys' => $keys, 'clicks' => $clicks, 'impressions' => $impr, 'ctr' => $impr ? $clicks / $impr : 0.0, 'position' => $pos];
        }

        return $rows;
    }

    private ?string $firstStart = null;

    /** The collector requests the current window first, so the first start date seen is the current period. */
    private function isCurrentSeed(array $body): bool
    {
        return $body['startDate'] === ($this->firstStart ??= $body['startDate']);
    }

    private function daily(string $start, string $end): array
    {
        $rows = [];
        for ($d = CarbonImmutable::parse($start); $d->lte(CarbonImmutable::parse($end)); $d = $d->addDay()) {
            $n = crc32($d->toDateString());
            $impr = 40000 + $n % 10000;
            $clicks = 2000 + $n % 500;
            $rows[] = ['keys' => [$d->toDateString()], 'clicks' => $clicks, 'impressions' => $impr, 'ctr' => $clicks / $impr, 'position' => 8 + ($n % 50) / 10];
        }

        return $rows;
    }
}
