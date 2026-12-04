<?php

namespace App\Services\Gsc;

use App\Models\Client;
use App\Models\GscFetchRun;
use App\Models\GscPropertyData;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Read side for the GSC Performance page and exports: everything comes from stored evidence. */
class PerformanceReader
{
    private const SORTS = [
        'label' => 'label',
        'cur_clicks' => 'cur_clicks', 'prev_clicks' => 'prev_clicks',
        'cur_impressions' => 'cur_impressions', 'prev_impressions' => 'prev_impressions',
        'cur_ctr' => 'cur_ctr', 'prev_ctr' => 'prev_ctr',
        'cur_position' => 'cur_position', 'prev_position' => 'prev_position',
        'change_clicks' => '(cur_clicks - prev_clicks)',
    ];

    /** Latest usable snapshot for exactly these dates + search type. */
    public function latestRun(Client $client, ComparisonPeriods $p, string $searchType): ?GscFetchRun
    {
        return GscFetchRun::where('client_id', $client->id)
            ->where('search_type', $searchType)
            ->whereDate('current_start', $p->currentStart)->whereDate('current_end', $p->currentEnd)
            ->whereDate('previous_start', $p->previousStart)->whereDate('previous_end', $p->previousEnd)
            ->whereIn('status', [GscFetchRun::STATUS_COMPLETED, GscFetchRun::STATUS_PARTIAL])
            ->latest('id')->first();
    }

    /** @return array{current:?GscPropertyData,previous:?GscPropertyData} */
    public function totals(GscFetchRun $run): array
    {
        $rows = GscPropertyData::where('gsc_fetch_run_id', $run->id)->where('granularity', 'total')->get()->keyBy('period');

        return ['current' => $rows->get('current'), 'previous' => $rows->get('previous')];
    }

    /**
     * Daily series aligned by day-of-period so the two periods can be overlaid.
     * Days without a returned row are null (never 0).
     */
    public function daily(GscFetchRun $run): array
    {
        $rows = GscPropertyData::where('gsc_fetch_run_id', $run->id)->where('granularity', 'daily')->get()->groupBy('period');
        $out = ['labels' => [], 'tooltips' => [], 'metrics' => []];
        $days = (int) config('gsc.period_days');

        foreach (['clicks', 'impressions', 'ctr', 'position'] as $m) {
            $out['metrics'][$m] = ['current' => array_fill(0, $days, null), 'previous' => array_fill(0, $days, null)];
        }
        for ($i = 0; $i < $days; $i++) {
            $cur = Carbon::parse($run->current_start)->addDays($i);
            $prev = Carbon::parse($run->previous_start)->addDays($i);
            $out['labels'][] = 'Day '.($i + 1);
            $out['tooltips'][] = $cur->format('D d M').' vs '.$prev->format('D d M');
            foreach (['current' => $cur, 'previous' => $prev] as $period => $date) {
                $row = ($rows[$period] ?? collect())->first(fn ($r) => $r->data_date->toDateString() === $date->toDateString());
                if ($row) {
                    $out['metrics']['clicks'][$period][$i] = $row->clicks;
                    $out['metrics']['impressions'][$period][$i] = $row->impressions;
                    $out['metrics']['ctr'][$period][$i] = round($row->ctr * 100, 4);
                    $out['metrics']['position'][$period][$i] = round($row->position, 2);
                }
            }
        }

        return $out;
    }

    public function dailyRows(GscFetchRun $run)
    {
        return GscPropertyData::where('gsc_fetch_run_id', $run->id)->where('granularity', 'daily')->orderBy('period')->orderBy('data_date')->get();
    }

    /** Pages or queries, current and previous side by side (NULL = no row returned for that period). */
    public function entities(GscFetchRun $run, string $tab, array $f, int $perPage = 25): LengthAwarePaginator
    {
        return $this->entityQuery($run, $tab, $f)->paginate($perPage)->withQueryString();
    }

    public function entityQuery(GscFetchRun $run, string $tab, array $f): Builder
    {
        [$table, $col, $hash] = $tab === 'queries' ? ['gsc_query_data', 'query', 'query_hash'] : ['gsc_page_data', 'page', 'page_hash'];

        $agg = DB::table($table)->where('gsc_fetch_run_id', $run->id)
            ->selectRaw("{$hash} as entity_hash, MIN({$col}) as label,
                CAST(MAX(CASE WHEN period='current' THEN clicks END) AS SIGNED) as cur_clicks, CAST(MAX(CASE WHEN period='previous' THEN clicks END) AS SIGNED) as prev_clicks,
                CAST(MAX(CASE WHEN period='current' THEN impressions END) AS SIGNED) as cur_impressions, CAST(MAX(CASE WHEN period='previous' THEN impressions END) AS SIGNED) as prev_impressions,
                MAX(CASE WHEN period='current' THEN ctr END) as cur_ctr, MAX(CASE WHEN period='previous' THEN ctr END) as prev_ctr,
                MAX(CASE WHEN period='current' THEN position END) as cur_position, MAX(CASE WHEN period='previous' THEN position END) as prev_position")
            ->groupBy($hash);

        if ($tab === 'queries') {
            $agg->where('page_hash', ''); // query-only rows; query x page rows are association data
        }
        if (filled($f['search'] ?? null)) {
            $agg->where($col, 'like', '%'.addcslashes($f['search'], '%_\\').'%');
        }

        // Filter/sort on plain columns of the derived table (aliases of aggregates cannot be used in expressions).
        $q = DB::query()->fromSub($agg, 't')->select('t.*');

        if (filled($f['min_impressions'] ?? null)) {
            $q->whereRaw('COALESCE(cur_impressions, prev_impressions, 0) >= ?', [(int) $f['min_impressions']]);
        }
        match ($f['presence'] ?? null) {
            'new' => $q->whereRaw('cur_impressions IS NOT NULL AND prev_impressions IS NULL'),
            'missing' => $q->whereRaw('cur_impressions IS NULL AND prev_impressions IS NOT NULL'),
            'both' => $q->whereRaw('cur_impressions IS NOT NULL AND prev_impressions IS NOT NULL'),
            default => null,
        };

        $sortKey = self::SORTS[$f['sort'] ?? ''] ?? self::SORTS['cur_clicks'];
        $dir = ($f['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
        $q->orderByRaw("({$sortKey}) IS NULL")->orderByRaw("{$sortKey} {$dir}")->orderBy('label');

        return $q;
    }
}
