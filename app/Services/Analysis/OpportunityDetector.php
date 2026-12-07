<?php

namespace App\Services\Analysis;

use App\Models\GscFetchRun;
use App\Models\GscUrlInspection;
use App\Services\Gsc\PerformanceReader;
use Illuminate\Support\Facades\DB;

/**
 * Deterministic, rule-driven opportunity detection over one stored GSC snapshot (no AI, no network).
 *
 * Every candidate selected in SQL is re-verified in PHP with the same Comparison formulas so boundary values
 * are exact. Detected findings record evidence and the detection reason; no causes are invented.
 * Rows with no current-period row are NOT treated as zero: they are counted as "not evaluated".
 */
class OpportunityDetector
{
    /** Tolerance for float noise when re-verifying SQL matches at exact threshold boundaries. */
    private const EPS = 1e-9;

    public function __construct(private PerformanceReader $reader, private PriorityScorer $scorer) {}

    /**
     * @return array{opportunities: array<int,array>, stats: array, gaps: array<int,array>}
     */
    public function detect(GscFetchRun $run, array $rules): array
    {
        $enabled = $rules['enabled_categories'];
        $incomplete = ! (($run->completeness['is_complete'] ?? true));
        $found = [];
        $stats = ['evaluated_pages' => 0, 'evaluated_queries' => 0, 'not_evaluated' => []];
        $gaps = [];
        $limit = (int) config('seo.max_opportunities_per_type');

        if (in_array('ranking_opportunity', $enabled, true)) {
            [$rows, $truncated] = $this->rankingOpportunities($run, $rules, $limit);
            foreach ($rows as $r) {
                $found[] = $this->build($run, 'ranking_opportunity', 'query', $r, $rules, $incomplete);
            }
            if ($truncated) {
                $gaps[] = ['type' => 'truncated', 'message' => "More keywords close to page 1 matched than the safety limit of {$limit}; the highest-impression ones were kept."];
            }
        }

        if (in_array('page_decline', $enabled, true)) {
            [$rows, $truncated, $missing] = $this->pageDecline($run, $rules, $limit);
            foreach ($rows as $r) {
                $found[] = $this->build($run, 'page_decline', 'page', $r, $rules, $incomplete);
            }
            if ($missing) {
                $stats['not_evaluated']['page_decline.page'] = $missing;
                $gaps[] = ['type' => 'not_evaluated', 'message' => "{$missing} page(s) met the previous-impression threshold but have no current-period row, so a decline could not be confirmed (no row is not treated as zero)."];
            }
            if ($truncated) {
                $gaps[] = ['type' => 'truncated', 'message' => "More declining pages matched than the safety limit of {$limit}; the largest impression losses were kept."];
            }
        }

        $wantIndexing = in_array('indexing_issue', $enabled, true);
        $wantMarkup = in_array('markup_issue', $enabled, true);
        if ($wantIndexing || $wantMarkup) {
            [$inspections, $rows] = $this->inspectedPages($run);
            if (! $rows) {
                $gaps[] = ['type' => 'not_evaluated', 'message' => 'No recent Google URL Inspection results were available for this snapshot, so indexing and structured-data problems could not be checked.'];
            }
            $perType = ['indexing_issue' => 0, 'markup_issue' => 0];
            foreach ($rows as $r) {
                $inspection = $inspections[$r->entity_hash];
                foreach (['indexing_issue' => $wantIndexing, 'markup_issue' => $wantMarkup] as $type => $wanted) {
                    $assessment = $wanted && $perType[$type] < $limit ? ($type === 'indexing_issue' ? $this->assessIndexing($inspection) : $this->assessMarkup($inspection)) : null;
                    if ($assessment) {
                        $perType[$type]++;
                        $found[] = $this->build($run, $type, 'page', $r, $rules, $incomplete, $assessment);
                    }
                }
            }
        }

        if (in_array('click_decline', $enabled, true)) {
            foreach (['page' => 'pages', 'query' => 'queries'] as $entityType => $tab) {
                [$rows, $truncated, $missing] = $this->clickDecline($run, $tab, $rules, $limit);
                foreach ($rows as $r) {
                    $found[] = $this->build($run, 'click_decline', $entityType, $r, $rules, $incomplete);
                }
                if ($missing) {
                    $stats['not_evaluated']["click_decline.{$entityType}"] = $missing;
                    $gaps[] = ['type' => 'not_evaluated', 'message' => "{$missing} {$entityType}(s) met the previous-click threshold but have no current-period row, so a decline could not be confirmed (no row is not treated as zero)."];
                }
                if ($truncated) {
                    $gaps[] = ['type' => 'truncated', 'message' => "More {$entityType} click declines matched than the safety limit of {$limit}; the largest were kept."];
                }
            }
        }

        if (in_array('low_ctr', $enabled, true)) {
            [$rows, $truncated] = $this->lowCtr($run, $rules, $limit);
            foreach ($rows as $r) {
                $found[] = $this->build($run, 'low_ctr', 'query', $r, $rules, $incomplete);
            }
            if ($truncated) {
                $gaps[] = ['type' => 'truncated', 'message' => "More low-CTR queries matched than the safety limit of {$limit}; the highest-impression ones were kept."];
            }
        }

        if (in_array('growing_impressions', $enabled, true)) {
            [$rows, $truncated, $newPages] = $this->growth($run, $rules, $limit);
            foreach ($rows as $r) {
                $found[] = $this->build($run, 'growing_impressions', 'page', $r, $rules, $incomplete);
            }
            if ($newPages) {
                $stats['not_evaluated']['growing_impressions.page'] = $newPages;
                $gaps[] = ['type' => 'not_evaluated', 'message' => "{$newPages} page(s) crossed the impression threshold but had no previous-period impressions, so growth % is undefined and they were not flagged."];
            }
            if ($truncated) {
                $gaps[] = ['type' => 'truncated', 'message' => "More growing pages matched than the safety limit of {$limit}; the largest gains were kept."];
            }
        }

        $found = $this->attachRelatedPages($run, $found, $rules, $incomplete);

        return ['opportunities' => $this->scorer->rank($found), 'stats' => $stats, 'gaps' => $gaps];
    }

    /** @return array{0:array,1:bool,2:int} rows, truncated, rows without a current period */
    private function clickDecline(GscFetchRun $run, string $tab, array $rules, int $limit): array
    {
        $base = fn () => $this->reader->entityQuery($run, $tab, []);

        $missing = (clone $base())->whereRaw('prev_clicks >= ?', [$rules['min_previous_clicks']])->whereRaw('cur_impressions IS NULL')->count();

        $q = $base()->whereRaw('prev_clicks >= ?', [$rules['min_previous_clicks']])
            ->whereRaw('cur_clicks IS NOT NULL')
            ->whereRaw('(prev_clicks - cur_clicks) >= ?', [$rules['min_clicks_lost']])
            ->whereRaw('(prev_clicks - cur_clicks) * 100 >= ? * prev_clicks', [$rules['decline_pct']])
            ->reorder()->orderByRaw('(prev_clicks - cur_clicks) desc')->orderBy('label');

        $rows = $q->limit($limit + 1)->get();
        $rows = $rows->filter(function ($r) use ($rules) {
            $cmp = $this->cmp($r);

            return ($cmp['changes']['clicks_abs'] ?? 0) <= -$rules['min_clicks_lost']
                && ($cmp['changes']['clicks_pct'] ?? 0) <= -$rules['decline_pct'] + self::EPS;
        })->values();

        return [$rows->take($limit)->all(), $rows->count() > $limit, $missing];
    }

    /**
     * Keywords ranking just outside the top 10 (by default positions 11-30) with real search demand.
     *
     * @return array{0:array,1:bool} rows, truncated
     */
    private function rankingOpportunities(GscFetchRun $run, array $rules, int $limit): array
    {
        $rows = $this->reader->entityQuery($run, 'queries', [])
            ->whereRaw('cur_clicks IS NOT NULL AND cur_impressions >= ?', [$rules['rank_min_impressions']])
            ->whereRaw('cur_position BETWEEN ? AND ?', [$rules['rank_position_min'], $rules['rank_position_max']])
            ->reorder()->orderByRaw('cur_impressions desc')->orderBy('label')
            ->limit($limit + 1)->get()
            ->filter(function ($r) use ($rules) {
                $position = $this->cmp($r)['current']['position'];

                return $position !== null
                    && $position >= $rules['rank_position_min'] - self::EPS
                    && $position <= $rules['rank_position_max'] + self::EPS;
            })->values();

        return [$rows->take($limit)->all(), $rows->count() > $limit];
    }

    /**
     * Pages that had steady impressions before and now show fewer impressions, fewer clicks AND a worse position.
     *
     * @return array{0:array,1:bool,2:int} rows, truncated, rows without a current period
     */
    private function pageDecline(GscFetchRun $run, array $rules, int $limit): array
    {
        $base = fn () => $this->reader->entityQuery($run, 'pages', [])->whereRaw('prev_impressions >= ?', [$rules['page_decline_min_prev_impressions']]);

        $missing = (clone $base())->whereRaw('cur_impressions IS NULL')->count();

        $rows = $base()->whereRaw('cur_impressions IS NOT NULL')
            ->whereRaw('(prev_impressions - cur_impressions) * 100 >= ? * prev_impressions', [$rules['page_decline_pct']])
            ->whereRaw('cur_clicks < prev_clicks')
            ->whereRaw('(cur_position - prev_position) >= ?', [$rules['page_decline_min_position_drop']])
            ->reorder()->orderByRaw('(prev_impressions - cur_impressions) desc')->orderBy('label')
            ->limit($limit + 1)->get()
            ->filter(function ($r) use ($rules) {
                $c = $this->cmp($r)['changes'];

                return ($c['impressions_pct'] ?? 0) <= -$rules['page_decline_pct'] + self::EPS
                    && ($c['clicks_abs'] ?? 0) < 0
                    && ($c['position_change'] ?? 0) >= $rules['page_decline_min_position_drop'] - self::EPS;
            })->values();

        return [$rows->take($limit)->all(), $rows->count() > $limit, $missing];
    }

    private function lowCtr(GscFetchRun $run, array $rules, int $limit): array
    {
        $rows = $this->reader->entityQuery($run, 'queries', [])
            ->whereRaw('cur_clicks IS NOT NULL AND cur_impressions >= ?', [$rules['min_query_impressions']])
            ->whereRaw('cur_clicks * 100 < ? * cur_impressions', [$rules['max_ctr_pct']])
            ->whereRaw('cur_position BETWEEN ? AND ?', [$rules['position_min'], $rules['position_max']])
            ->reorder()->orderByRaw('cur_impressions desc')->orderBy('label')
            ->limit($limit + 1)->get()
            ->filter(function ($r) use ($rules) {
                $ctr = $this->cmp($r)['current']['ctr_pct'];

                return $ctr !== null && $ctr < $rules['max_ctr_pct'] - self::EPS;
            })->values();

        return [$rows->take($limit)->all(), $rows->count() > $limit];
    }

    private function growth(GscFetchRun $run, array $rules, int $limit): array
    {
        $base = fn () => $this->reader->entityQuery($run, 'pages', [])->whereRaw('cur_impressions >= ?', [$rules['min_page_impressions']]);

        $newPages = (clone $base())->whereRaw('prev_impressions IS NULL OR prev_impressions = 0')->count();

        $rows = $base()->whereRaw('prev_impressions > 0')
            ->whereRaw('(cur_impressions - prev_impressions) * 100 >= ? * prev_impressions', [$rules['impression_growth_pct']])
            ->reorder()->orderByRaw('(cur_impressions - prev_impressions) desc')->orderBy('label')
            ->limit($limit + 1)->get()
            ->filter(fn ($r) => ($this->cmp($r)['changes']['impressions_pct'] ?? 0) >= $rules['impression_growth_pct'] - self::EPS)->values();

        return [$rows->take($limit)->all(), $rows->count() > $limit, $newPages];
    }

    /**
     * Pages of this snapshot that have a recent Google URL Inspection result.
     *
     * @return array{0:array<string,GscUrlInspection>,1:array<int,object>}
     */
    private function inspectedPages(GscFetchRun $run): array
    {
        $inspections = GscUrlInspection::where('client_id', $run->client_id)
            ->where('inspected_at', '>=', now()->subHours((int) config('seo.inspection.max_age_hours')))
            ->get()->keyBy('url_hash')->all();
        if (! $inspections) {
            return [[], []];
        }
        $rows = $this->reader->entityQuery($run, 'pages', [])->whereIn('entity_hash', array_keys($inspections))
            ->reorder()->orderByRaw('GREATEST(COALESCE(cur_impressions, 0), COALESCE(prev_impressions, 0)) desc')->orderBy('label')->get()->all();

        return [$inspections, $rows];
    }

    /**
     * Index-status problems Google reports for a page, or null when it is indexed normally. Deliberate exclusions
     * (redirects, alternate pages with a proper canonical) are not problems.
     *
     * @return null|array{problems:array<int,string>,severity:float,inspection:array}
     */
    private function assessIndexing(GscUrlInspection $i): ?array
    {
        $problems = [];
        $coverage = mb_strtolower((string) $i->coverage_state);
        $coverageRules = [
            ['/\b404\b|not found/', 'the page returns 404 (not found)', 1.0],
            ['/server error|5xx/', 'the server returns an error (5xx) when Google fetches it', 1.0],
            ['/blocked by robots/', 'it is blocked by robots.txt', 1.0],
            ['/noindex/', 'it is excluded by a noindex directive', 1.0],
            ['/unauthorized|\b401\b|forbidden|\b403\b/', 'Google is denied access (401/403)', 0.9],
            ['/soft 404/', 'Google treats the page as a soft 404', 0.8],
            ['/crawl anomaly|redirect error/', 'Google hit a crawl or redirect error', 0.8],
            ['/crawled - currently not indexed/', 'Google crawled it but chose not to index it', 0.7],
            ['/discovered - currently not indexed/', 'Google knows the URL but has not crawled or indexed it yet', 0.6],
            ['/duplicate/', 'Google treats it as a duplicate of another page', 0.6],
        ];
        $severity = 0.0;
        $add = function (string $label, float $weight) use (&$problems, &$severity) {
            $problems[$label] = $label;
            $severity = max($severity, $weight);
        };
        foreach ($coverageRules as [$pattern, $label, $weight]) {
            if (preg_match($pattern, $coverage)) {
                $add($label, $weight);
            }
        }
        if (in_array($i->indexing_state, ['BLOCKED_BY_META_TAG', 'BLOCKED_BY_HTTP_HEADER'], true)) {
            $add('indexing is blocked by a noindex tag or X-Robots-Tag header', 1.0);
        }
        if ($i->robots_txt_state === 'DISALLOWED' || $i->indexing_state === 'BLOCKED_BY_ROBOTS_TXT') {
            $add('it is blocked by robots.txt', 1.0);
        }
        $fetchProblems = ['NOT_FOUND' => ['the page returns 404 (not found)', 1.0], 'SERVER_ERROR' => ['the server returns an error (5xx) when Google fetches it', 1.0], 'SOFT_404' => ['Google treats the page as a soft 404', 0.8],
            'ACCESS_DENIED' => ['Google is denied access (401/403)', 0.9], 'ACCESS_FORBIDDEN' => ['Google is denied access (401/403)', 0.9], 'BLOCKED_4XX' => ['Google is denied access (401/403)', 0.9],
            'REDIRECT_ERROR' => ['Google hit a crawl or redirect error', 0.8], 'INTERNAL_CRAWL_ERROR' => ['Google hit a crawl or redirect error', 0.8], 'INVALID_URL' => ['the URL is invalid for Google', 0.8]];
        if (isset($fetchProblems[$i->page_fetch_state])) {
            $add(...$fetchProblems[$i->page_fetch_state]);
        }
        if ($i->user_canonical && $i->google_canonical && RuleSet::normaliseUrl($i->user_canonical) !== RuleSet::normaliseUrl($i->google_canonical)) {
            $add('Google chose a different canonical URL than the one declared on the page', 0.6);
        }
        if (! $problems && $i->verdict === 'FAIL') {
            $add('Google reports the page as not indexed ('.($i->coverage_state ?: 'no detail given').')', 0.7);
        }
        if (! $problems) {
            return null;
        }

        return ['problems' => array_values($problems), 'severity' => $severity, 'inspection' => $this->inspectionEvidence($i, array_values($problems), $severity)];
    }

    /**
     * Structured-data (rich result / merchant listing) ERRORS Google reports. Warnings are not findings.
     *
     * @return null|array{problems:array<int,string>,severity:float,inspection:array}
     */
    private function assessMarkup(GscUrlInspection $i): ?array
    {
        $problems = [];
        foreach ($i->rich_items ?? [] as $item) {
            $errors = collect($item['issues'] ?? [])->filter(fn ($x) => mb_strtoupper((string) ($x['severity'] ?? '')) === 'ERROR')
                ->map(fn ($x) => mb_substr(trim((string) ($x['message'] ?? 'unspecified error')), 0, 200))->countBy()->all();
            foreach ($errors as $message => $count) {
                $problems[] = ($item['type'] ?? 'Structured data').': '.$message.($count > 1 ? " (x{$count})" : '');
            }
        }
        $problems = array_slice($problems, 0, 10);
        if (! $problems && $i->rich_verdict === 'FAIL') {
            $problems[] = 'Google reports structured data errors on this page (no detail given)';
        }
        if (! $problems) {
            return null;
        }
        $severity = collect($i->rich_items ?? [])->flatMap(fn ($x) => $x['issues'] ?? [])->contains(fn ($x) => mb_strtoupper((string) ($x['severity'] ?? '')) === 'ERROR') ? 0.8 : 0.6;

        return ['problems' => $problems, 'severity' => $severity, 'inspection' => $this->inspectionEvidence($i, $problems, $severity)];
    }

    private function inspectionEvidence(GscUrlInspection $i, array $problems, float $severity): array
    {
        return [
            'url' => $i->url, 'verdict' => $i->verdict, 'coverage_state' => $i->coverage_state, 'indexing_state' => $i->indexing_state, 'robots_txt_state' => $i->robots_txt_state,
            'page_fetch_state' => $i->page_fetch_state, 'last_crawl' => $i->last_crawl_at?->toDateString(), 'google_canonical' => $i->google_canonical, 'user_canonical' => $i->user_canonical,
            'rich_verdict' => $i->rich_verdict, 'inspected' => $i->inspected_at?->toDateString(), 'problems' => $problems, 'severity' => $severity,
        ];
    }

    private function cmp(object $r): array
    {
        return Comparison::compare(
            $r->cur_impressions === null ? null : ['clicks' => $r->cur_clicks, 'impressions' => $r->cur_impressions, 'position' => $r->cur_position],
            $r->prev_impressions === null ? null : ['clicks' => $r->prev_clicks, 'impressions' => $r->prev_impressions, 'position' => $r->prev_position],
        );
    }

    private function build(GscFetchRun $run, string $type, string $entityType, object $r, array $rules, bool $incomplete, ?array $inspection = null): array
    {
        $cmp = $this->cmp($r);
        $c = $cmp['changes'];
        $cur = $cmp['current'];
        $prev = $cmp['previous'];

        $reason = match ($type) {
            'indexing_issue' => sprintf('Google URL Inspection reports: %s. The page had %s impressions in the current period (previous period: %s). Inspected %s; this is Google\'s last known state of the page, not a live crawl.',
                implode('; ', $inspection['problems'] ?? []), $this->n($cur['impressions']), $this->n($prev['impressions']), $inspection['inspection']['inspected'] ?? 'recently'),
            'markup_issue' => sprintf('Google URL Inspection found structured data errors: %s. The page had %s impressions in the current period (previous period: %s). Inspected %s; errors can make a page ineligible for rich results or merchant listings.',
                implode('; ', $inspection['problems'] ?? []), $this->n($cur['impressions']), $this->n($prev['impressions']), $inspection['inspection']['inspected'] ?? 'recently'),
            'ranking_opportunity' => sprintf('Keyword ranks at average position %s with %s impressions and %s clicks; it is not yet in the top 10 (page 1)%s. Rule: position %s-%s and at least %s impressions.',
                $this->n($cur['position'], 1), $this->n($cur['impressions']), $this->n($cur['clicks']),
                $c['position_change'] === null ? '' : sprintf('. Previous average position %s (%s)', $this->n($prev['position'], 1), $c['position_direction']),
                $this->n($rules['rank_position_min']), $this->n($rules['rank_position_max']), $this->n($rules['rank_min_impressions'])),
            'page_decline' => sprintf('Impressions fell from %s to %s (%s%%), clicks fell from %s to %s and average position worsened from %s to %s. Rule: at least %s previous impressions, %s%% impression drop, fewer clicks and a position drop of at least %s.',
                $this->n($prev['impressions']), $this->n($cur['impressions']), $this->n($c['impressions_pct'], 1), $this->n($prev['clicks']), $this->n($cur['clicks']),
                $this->n($prev['position'], 1), $this->n($cur['position'], 1), $this->n($rules['page_decline_min_prev_impressions']), $this->n($rules['page_decline_pct']), $this->n($rules['page_decline_min_position_drop'])),
            'click_decline' => sprintf('Clicks fell from %s to %s (%s clicks, %s%%). Rule: at least %s%% decline and %s clicks lost with at least %s previous clicks.',
                $this->n($prev['clicks']), $this->n($cur['clicks']), $this->n($c['clicks_abs']), $this->n($c['clicks_pct'], 1), $this->n($rules['decline_pct']), $this->n($rules['min_clicks_lost']), $this->n($rules['min_previous_clicks'])),
            'low_ctr' => sprintf('%s impressions with CTR %s%% at average position %s. Rule: at least %s impressions, CTR below %s%%, position %s-%s. Low CTR alone does not establish a metadata problem.',
                $this->n($cur['impressions']), $this->n($cur['ctr_pct'], 2), $this->n($cur['position'], 1), $this->n($rules['min_query_impressions']), $this->n($rules['max_ctr_pct']), $this->n($rules['position_min']), $this->n($rules['position_max'])),
            default => sprintf('Impressions grew from %s to %s (+%s, +%s%%). Rule: at least %s impressions and %s%% growth. Clicks, position and relevance still need assessment.',
                $this->n($prev['impressions']), $this->n($cur['impressions']), $this->n($c['impressions_abs']), $this->n($c['impressions_pct'], 1), $this->n($rules['min_page_impressions']), $this->n($rules['impression_growth_pct'])),
        };

        $opp = [
            'type' => $type,
            'entity_type' => $entityType,
            'entity' => (string) $r->label,
            'entity_hash' => $r->entity_hash,
            'related_page' => null,
            'current_metrics' => $cur,
            'previous_metrics' => $prev,
            'changes' => $c,
            'detection_reason' => $reason,
            'dedupe_key' => sha1(implode('|', [$run->client_id, $type, $entityType, $r->entity_hash])),
            'evidence' => [
                'source' => ['gsc_fetch_run_id' => $run->id, 'dataset' => $entityType === 'page' ? 'gsc_page_data' : 'gsc_query_data', 'property' => $run->property_identifier, 'search_type' => $run->search_type],
                'state' => $cmp['state'],
                'thresholds' => array_intersect_key($rules, array_flip($this->thresholdKeys($type))),
                'position_note' => 'Position change is diagnostic only; lower position numbers are better.',
            ] + ($inspection ? ['inspection' => $inspection['inspection']] : []),
        ];

        return $opp + $this->scorer->score($opp, $rules, $incomplete);
    }

    /**
     * For query findings, attach the top current-period pages ONLY when query-to-page rows were collected
     * (so the association is confirmed by GSC data). Re-scores because importance depends on the related page.
     */
    private function attachRelatedPages(GscFetchRun $run, array $found, array $rules, bool $incomplete): array
    {
        $queries = array_values(array_filter($found, fn ($o) => $o['entity_type'] === 'query'));
        if (! $queries || ! DB::table('gsc_query_data')->where('gsc_fetch_run_id', $run->id)->where('page_hash', '!=', '')->exists()) {
            return $found;
        }
        foreach ($found as &$o) {
            if ($o['entity_type'] !== 'query') {
                continue;
            }
            $pages = DB::table('gsc_query_data')->where('gsc_fetch_run_id', $run->id)->where('period', 'current')
                ->where('query_hash', $o['entity_hash'])->where('page_hash', '!=', '')
                ->orderByDesc('clicks')->orderByDesc('impressions')->limit(3)->get(['page', 'clicks', 'impressions', 'position']);
            if ($pages->isNotEmpty()) {
                $o['related_page'] = $pages->first()->page;
                $o['evidence']['confirmed_pages'] = $pages->map(fn ($p) => ['page' => $p->page, 'clicks' => (int) $p->clicks, 'impressions' => (int) $p->impressions, 'position' => (float) $p->position])->all();
                $s = $this->scorer->score($o, $rules, $incomplete);
                foreach (['priority', 'priority_score', 'priority_reason', 'impact_value', 'components'] as $k) {
                    $o[$k] = $s[$k];
                }
            }
        }

        return $found;
    }

    private function thresholdKeys(string $type): array
    {
        return match ($type) {
            'indexing_issue', 'markup_issue' => ['inspect_max_pages'],
            'ranking_opportunity' => ['rank_position_min', 'rank_position_max', 'rank_min_impressions'],
            'page_decline' => ['page_decline_min_prev_impressions', 'page_decline_pct', 'page_decline_min_position_drop'],
            'click_decline' => ['min_previous_clicks', 'min_clicks_lost', 'decline_pct'],
            'low_ctr' => ['min_query_impressions', 'max_ctr_pct', 'position_min', 'position_max'],
            default => ['min_page_impressions', 'impression_growth_pct'],
        };
    }

    private function n(null|int|float $v, int $dec = 0): string
    {
        return $v === null ? 'n/a' : number_format((float) $v, $dec === 0 && floor((float) $v) != (float) $v ? 2 : $dec);
    }
}
