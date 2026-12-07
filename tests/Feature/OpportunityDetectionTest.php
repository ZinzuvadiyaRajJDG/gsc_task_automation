<?php

namespace Tests\Feature;

use App\Models\SeoRuleChange;
use App\Services\Analysis\OpportunityDetector;
use App\Services\Analysis\PriorityScorer;
use App\Services\Analysis\RuleSet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Steps 14-16: detection rules, boundaries, rule configuration and deterministic priority. */
class OpportunityDetectionTest extends TestCase
{
    use RefreshDatabase;

    /** The original three categories; most boundary tests below exercise these explicitly. */
    private const LEGACY = ['enabled_categories' => ['click_decline', 'low_ctr', 'growing_impressions']];

    private function detect($run, array $override = [], $client = null)
    {
        $rules = array_replace(app(RuleSet::class)->effective($client), self::LEGACY, $override);

        return app(OpportunityDetector::class)->detect($run, $rules);
    }

    private function fixture(array $extraPages = [], array $extraQueries = [], array $queryPages = [], bool $complete = true)
    {
        $client = $this->client();
        $pages = [
            // [current(clicks, impressions, position), previous(...)]
            'https://x.test/exact-boundary' => [[8, 400, 5.0], [10, 380, 4.0]],   // exactly -20% and -2 clicks: qualifies
            'https://x.test/one-click' => [[4, 100, 5.0], [5, 100, 5.0]],          // -1 click (20%): below min clicks lost
            'https://x.test/nineteen-pct' => [[81, 900, 5.0], [100, 900, 5.0]],   // -19%: below 20%
            'https://x.test/low-previous' => [[0, 50, 5.0], [4, 60, 5.0]],         // previous 4 < 5: insufficient data
            'https://x.test/vanished' => [null, [30, 500, 3.0]],                   // no current row: not evaluated
            'https://x.test/big-drop' => [[40, 1000, 6.0], [100, 1000, 3.0]],      // -60% -60 clicks
            'https://x.test/grower' => [[10, 240, 9.0], [8, 200, 9.0]],            // +20% impressions exactly, 240 >= 200
            'https://x.test/grower-small' => [[10, 199, 9.0], [8, 100, 9.0]],      // 199 < 200
            'https://x.test/grower-slow' => [[10, 500, 9.0], [8, 450, 9.0]],       // +11%
            'https://x.test/new-page' => [[20, 600, 7.0], null],                   // no previous: growth undefined
        ] + $extraPages;
        $queries = [
            'low ctr query' => [[0, 100, 8.0], [1, 90, 8.0]],
            'ctr boundary' => [[1, 200, 8.0], [1, 200, 8.0]],                      // exactly 0.5%: not below
            'few impressions' => [[0, 49, 8.0], [0, 40, 8.0]],
            'far position' => [[0, 500, 45.0], [0, 500, 45.0]],
            'healthy' => [[30, 300, 2.0], [28, 300, 2.0]],
        ] + $extraQueries;

        $run = $this->snapshot($client, $pages, $queries, $queryPages, null, $complete);

        return [$client, $run];
    }

    private function byKey(array $opps): array
    {
        $out = [];
        foreach ($opps as $o) {
            $out[$o['type'].':'.$o['entity']] = $o;
        }

        return $out;
    }

    public function test_qualifying_inputs_are_detected_and_non_qualifying_ones_are_not(): void
    {
        [, $run] = $this->fixture();
        $res = $this->detect($run);
        $keys = array_keys($this->byKey($res['opportunities']));
        sort($keys);

        $this->assertSame([
            'click_decline:https://x.test/big-drop',
            'click_decline:https://x.test/exact-boundary',
            'growing_impressions:https://x.test/grower',
            'low_ctr:low ctr query',
        ], $keys);
    }

    public function test_indexing_markup_keyword_and_page_decline_checks_are_the_default_categories(): void
    {
        [, $run] = $this->fixture();
        $res = app(OpportunityDetector::class)->detect($run, app(RuleSet::class)->effective());

        $this->assertSame(['indexing_issue', 'markup_issue', 'ranking_opportunity', 'page_decline'], RuleSet::defaults()['enabled_categories']);
        $this->assertSame([], array_values(array_intersect(array_column($res['opportunities'], 'type'), ['click_decline', 'low_ctr', 'growing_impressions'])));
    }

    public function test_keywords_ranking_just_outside_the_top_10_are_ranking_opportunities(): void
    {
        $run = $this->snapshot($this->client(), [], [
            'position twenty' => [[2, 300, 20.0], [1, 250, 24.0]],
            'exact best boundary' => [[1, 30, 11.0], [1, 30, 11.0]],          // position 11 and 30 impressions: qualifies
            'exact worst boundary' => [[0, 40, 30.0], [0, 40, 30.0]],         // position 30: qualifies
            'already top ten' => [[20, 400, 9.5], [20, 400, 9.5]],
            'too far' => [[0, 400, 30.5], [0, 400, 30.5]],
            'too few impressions' => [[0, 29, 15.0], [0, 29, 15.0]],
        ]);
        $o = $this->byKey($this->detect($run, ['enabled_categories' => ['ranking_opportunity']])['opportunities']);
        $keys = array_keys($o);
        sort($keys);

        $this->assertSame(['ranking_opportunity:exact best boundary', 'ranking_opportunity:exact worst boundary', 'ranking_opportunity:position twenty'], $keys);
        $twenty = $o['ranking_opportunity:position twenty'];
        $this->assertSame('query', $twenty['entity_type']);
        $this->assertStringContainsString('average position 20.0', $twenty['detection_reason']);
        $this->assertStringContainsString('top 10', $twenty['detection_reason']);
        $this->assertSame(1.0, $twenty['components']['position'], 'improving from 24 to 20 scores full momentum');
        $this->assertGreaterThan($o['ranking_opportunity:exact worst boundary']['priority_score'], $o['ranking_opportunity:exact best boundary']['priority_score'], 'closer to page 1 ranks higher');
    }

    public function test_pages_losing_impressions_clicks_and_position_are_page_declines(): void
    {
        $run = $this->snapshot($this->client(), [
            'https://x.test/decliner' => [[20, 400, 9.0], [50, 800, 6.0]],
            'https://x.test/boundary' => [[8, 80, 7.0], [10, 100, 6.0]],       // exactly -20% impressions, -1.0 position, fewer clicks
            'https://x.test/position-steady' => [[20, 400, 6.5], [50, 800, 6.0]],
            'https://x.test/clicks-steady' => [[50, 400, 9.0], [50, 800, 6.0]],
            'https://x.test/small-before' => [[1, 40, 9.0], [5, 99, 6.0]],
            'https://x.test/vanished' => [null, [10, 500, 4.0]],
        ]);
        $res = $this->detect($run, ['enabled_categories' => ['page_decline']]);
        $o = $this->byKey($res['opportunities']);
        $keys = array_keys($o);
        sort($keys);

        $this->assertSame(['page_decline:https://x.test/boundary', 'page_decline:https://x.test/decliner'], $keys);
        $this->assertStringContainsString('Impressions fell from 800 to 400', $o['page_decline:https://x.test/decliner']['detection_reason']);
        $this->assertStringContainsString('clicks fell from 50 to 20', $o['page_decline:https://x.test/decliner']['detection_reason']);
        $this->assertSame(1, $res['stats']['not_evaluated']['page_decline.page'], 'a missing current row is a gap, not a decline');
    }

    public function test_keyword_ranking_range_must_be_in_order(): void
    {
        [, $errors] = app(RuleSet::class)->validate(['rank_position_min' => 25, 'rank_position_max' => 15]);
        $this->assertArrayHasKey('rank_position_max', $errors);
    }

    public function test_boundaries_are_inclusive_for_decline_and_growth_and_exclusive_for_ctr(): void
    {
        [, $run] = $this->fixture();
        $o = $this->byKey($this->detect($run)['opportunities']);
        $this->assertArrayHasKey('click_decline:https://x.test/exact-boundary', $o, 'exactly 20% and 2 clicks lost qualifies');
        $this->assertArrayHasKey('growing_impressions:https://x.test/grower', $o, 'exactly 20% growth and 200 impressions qualifies');
        $this->assertArrayNotHasKey('low_ctr:ctr boundary', $o, 'CTR exactly at the threshold is not below it');
        $this->assertArrayNotHasKey('click_decline:https://x.test/one-click', $o, 'a single lost click is never flagged');
        $this->assertArrayNotHasKey('click_decline:https://x.test/nineteen-pct', $o);
    }

    public function test_evidence_and_detection_reason_are_recorded_without_inventing_causes(): void
    {
        [, $run] = $this->fixture();
        $o = $this->byKey($this->detect($run)['opportunities'])['click_decline:https://x.test/big-drop'];
        $this->assertEqualsWithDelta(-60.0, $o['changes']['clicks_pct'], 1e-9);
        $this->assertSame(100.0, $o['previous_metrics']['clicks']);
        $this->assertSame(40.0, $o['current_metrics']['clicks']);
        $this->assertStringContainsString('Clicks fell from 100 to 40', $o['detection_reason']);
        $this->assertSame($run->id, $o['evidence']['source']['gsc_fetch_run_id']);
        $this->assertSame(20.0, (float) $o['evidence']['thresholds']['decline_pct']);
        $this->assertSame('declined', $o['changes']['position_direction'], 'position moved 3 -> 6: diagnostic only');
        $this->assertStringNotContainsStringIgnoringCase('because', $o['detection_reason']);
    }

    public function test_missing_current_rows_and_new_pages_are_reported_as_gaps_not_findings(): void
    {
        [, $run] = $this->fixture();
        $res = $this->detect($run);
        $this->assertSame(1, $res['stats']['not_evaluated']['click_decline.page']);
        $this->assertSame(1, $res['stats']['not_evaluated']['growing_impressions.page']);
        $this->assertCount(2, array_filter($res['gaps'], fn ($g) => $g['type'] === 'not_evaluated'));
        $this->assertArrayNotHasKey('click_decline:https://x.test/vanished', $this->byKey($res['opportunities']));
    }

    public function test_zero_opportunities_is_a_valid_result(): void
    {
        $client = $this->client();
        $run = $this->snapshot($client, ['https://x.test/a' => [[10, 300, 4.0], [10, 300, 4.0]]], ['steady' => [[20, 400, 3.0], [20, 400, 3.0]]]);
        $res = $this->detect($run);
        $this->assertSame([], $res['opportunities']);
    }

    public function test_empty_snapshot_does_not_error(): void
    {
        $run = $this->snapshot($this->client());
        $this->assertSame([], $this->detect($run)['opportunities']);
    }

    public function test_overlapping_findings_on_one_entity_stay_separate_by_category(): void
    {
        // Same page: impressions up 100% while clicks fall 50%: two different, both real, categories.
        $client = $this->client();
        $run = $this->snapshot($client, ['https://x.test/both' => [[10, 1000, 6.0], [20, 500, 6.0]]]);
        $o = $this->detect($run)['opportunities'];
        $types = array_column($o, 'type');
        sort($types);
        $this->assertSame(['click_decline', 'growing_impressions'], $types);
        $this->assertCount(2, array_unique(array_column($o, 'dedupe_key')));
    }

    public function test_rule_changes_have_reproducible_impact_on_detection(): void
    {
        [, $run] = $this->fixture();
        $this->assertCount(4, $this->detect($run)['opportunities']);
        $this->assertCount(3, $this->detect($run, ['decline_pct' => 25])['opportunities'], 'exact-boundary 20% drops out at 25%');
        $this->assertCount(3, $this->detect($run, ['min_clicks_lost' => 3])['opportunities']);
        $this->assertCount(2, $this->detect($run, ['enabled_categories' => ['click_decline']])['opportunities']);
        $this->assertCount(0, $this->detect($run, ['enabled_categories' => []])['opportunities']);
        $this->assertCount(5, $this->detect($run, ['max_ctr_pct' => 1.0])['opportunities'], 'ctr-boundary (0.5%) now below 1.0%');
        $this->assertSame($this->detect($run), $this->detect($run), 'same rules + same data = identical output');
    }

    public function test_incomplete_source_data_lowers_reliability_in_the_score(): void
    {
        [, $full] = $this->fixture();
        [, $partial] = $this->fixture(complete: false);
        $a = $this->byKey($this->detect($full)['opportunities'])['click_decline:https://x.test/big-drop'];
        $b = $this->byKey($this->detect($partial)['opportunities'])['click_decline:https://x.test/big-drop'];
        $this->assertEqualsWithDelta($a['priority_score'] * 0.8, $b['priority_score'], 0.02);
        $this->assertSame(0.8, $b['components']['reliability']);
    }

    public function test_query_findings_get_related_pages_only_when_the_association_was_collected(): void
    {
        [, $without] = $this->fixture();
        $this->assertNull($this->byKey($this->detect($without)['opportunities'])['low_ctr:low ctr query']['related_page']);

        [, $with] = $this->fixture(queryPages: [['low ctr query', 'https://x.test/landing', 0, 60, 8.0], ['low ctr query', 'https://x.test/other', 0, 40, 8.0]]);
        $o = $this->byKey($this->detect($with)['opportunities'])['low_ctr:low ctr query'];
        $this->assertSame('https://x.test/landing', $o['related_page']);
        $this->assertCount(2, $o['evidence']['confirmed_pages']);
    }

    public function test_results_are_capped_and_truncation_is_reported(): void
    {
        config(['seo.max_opportunities_per_type' => 2]);
        $pages = [];
        for ($i = 1; $i <= 5; $i++) {
            $pages["https://x.test/drop-{$i}"] = [[10, 300, 4.0], [10 + $i * 10, 300, 4.0]];
        }
        $run = $this->snapshot($this->client(), $pages);
        $res = $this->detect($run);
        $this->assertCount(2, $res['opportunities']);
        $this->assertNotEmpty(array_filter($res['gaps'], fn ($g) => $g['type'] === 'truncated'));
        $this->assertSame(['https://x.test/drop-5', 'https://x.test/drop-4'], array_column($res['opportunities'], 'entity'), 'largest losses kept');
    }

    // ----- Step 15: configurable rules ------------------------------------------------------

    public function test_rules_defaults_global_and_client_overrides_with_history(): void
    {
        $rs = app(RuleSet::class);
        $admin = $this->admin();
        $a = $this->client();
        $b = $this->client();

        $this->assertSame(20, (int) $rs->effective()['decline_pct']);
        $this->assertSame(3, $rs->effective()['task_limit']);

        $rs->save('global', ['decline_pct' => 30.0], $admin);
        $this->assertSame(30.0, (float) $rs->effective($a)['decline_pct']);
        $this->assertSame('global', $rs->sources($a)['decline_pct']);

        $rs->save((string) $a->id, ['decline_pct' => 40.0, 'min_clicks_lost' => 2], $admin);
        $this->assertSame(40.0, (float) $rs->effective($a)['decline_pct']);
        $this->assertSame(30.0, (float) $rs->effective($b)['decline_pct'], 'other clients unaffected');
        $this->assertSame('client', $rs->sources($a)['decline_pct']);
        $this->assertSame('default', $rs->sources($a)['min_clicks_lost'], 'value equal to inherited default is not stored as an override');

        $this->assertGreaterThanOrEqual(2, SeoRuleChange::where('rule_key', 'decline_pct')->count());
        $change = SeoRuleChange::where('scope_key', (string) $a->id)->where('rule_key', 'decline_pct')->first();
        $this->assertEquals(30, $change->old_value);
        $this->assertEquals(40, $change->new_value);
        $this->assertSame($admin->id, $change->changed_by);
    }

    public function test_restore_defaults_for_global_and_client_scope(): void
    {
        $rs = app(RuleSet::class);
        $a = $this->client();
        $rs->save('global', ['decline_pct' => 30.0], null);
        $rs->save((string) $a->id, ['decline_pct' => 50.0], null);
        $this->assertSame(1, $rs->restore((string) $a->id, null));
        $this->assertSame(30.0, (float) $rs->effective($a)['decline_pct'], 'client falls back to global');
        $rs->restore('global', null);
        $this->assertSame(20.0, (float) $rs->effective($a)['decline_pct'], 'global falls back to built-in default');
    }

    public function test_rule_validation_rejects_invalid_values(): void
    {
        $rs = app(RuleSet::class);
        foreach ([
            ['decline_pct' => '0'], ['decline_pct' => '101'], ['decline_pct' => 'abc'], ['decline_pct' => ''],
            ['min_clicks_lost' => '1.5'], ['min_clicks_lost' => '0'], ['task_limit' => '4'], ['task_limit' => '0'],
            ['max_ctr_pct' => '0'], ['enabled_categories' => ['made_up']], ['critical_urls' => 'not a url'], ['critical_urls' => 'javascript:alert(1)'],
        ] as $bad) {
            [, $errors] = $rs->validate($bad);
            $this->assertNotEmpty($errors, 'should reject '.json_encode($bad));
        }
        [$clean, $errors] = $rs->validate(['task_limit' => '3', 'decline_pct' => '25.5', 'min_clicks_lost' => '4']);
        $this->assertSame([], $errors);
        $this->assertSame(3, $clean['task_limit']);
        $this->assertSame(25.5, $clean['decline_pct']);

        [, $errors] = $rs->validate(['position_min' => '10', 'position_max' => '5']);
        $this->assertArrayHasKey('position_max', $errors);
        [, $errors] = $rs->validate(['position_max' => '3'], ['position_min' => 5]);
        $this->assertArrayHasKey('position_max', $errors, 'cross-checked against the inherited value');
    }

    public function test_task_limit_can_never_exceed_three_even_if_stored_directly(): void
    {
        $this->assertSame(3, config('seo.rules.task_limit.max'));
        [, $errors] = app(RuleSet::class)->validate(['task_limit' => 10]);
        $this->assertArrayHasKey('task_limit', $errors);
    }

    public function test_snapshot_captures_the_exact_rules_and_their_sources(): void
    {
        $rs = app(RuleSet::class);
        $a = $this->client();
        $rs->save((string) $a->id, ['decline_pct' => 35.0], null);
        $snap = $rs->snapshot($a);
        $this->assertSame(35.0, (float) $snap['effective']['decline_pct']);
        $this->assertSame('client', $snap['sources']['decline_pct']);
        $rs->save((string) $a->id, ['decline_pct' => 50.0], null);
        $this->assertSame(35.0, (float) $snap['effective']['decline_pct'], 'a snapshot is a value, unaffected by later edits');
    }

    // ----- Step 16: priority -----------------------------------------------------------------

    public function test_priority_is_deterministic_and_tie_broken_by_entity(): void
    {
        $pages = [];
        foreach (['b', 'a', 'c'] as $n) {
            $pages["https://x.test/{$n}"] = [[50, 900, 5.0], [100, 900, 5.0]]; // identical numbers => identical scores
        }
        $run = $this->snapshot($this->client(), $pages);
        $first = $this->detect($run)['opportunities'];
        $this->assertSame(['https://x.test/a', 'https://x.test/b', 'https://x.test/c'], array_column($first, 'entity'));
        $this->assertSame([1, 2, 3], array_column($first, 'rank'));
        $this->assertSame($first, $this->detect($run)['opportunities']);
    }

    public function test_business_critical_urls_raise_priority_but_url_text_alone_never_does(): void
    {
        $pages = [
            'https://x.test/pricing' => [[70, 900, 5.0], [100, 900, 5.0]],   // sounds important: no flag => no boost
            'https://x.test/blog/misc' => [[70, 900, 5.0], [100, 900, 5.0]],
        ];
        $client = $this->client();
        $run = $this->snapshot($client, $pages);
        $plain = $this->byKey($this->detect($run)['opportunities']);
        $this->assertSame($plain['click_decline:https://x.test/pricing']['priority_score'], $plain['click_decline:https://x.test/blog/misc']['priority_score']);

        app(RuleSet::class)->save((string) $client->id, ['critical_urls' => ['https://X.test/blog/misc/']], null);
        $boosted = $this->byKey($this->detect($run, [], $client)['opportunities']);
        $this->assertEqualsWithDelta($plain['click_decline:https://x.test/blog/misc']['priority_score'] + 25, $boosted['click_decline:https://x.test/blog/misc']['priority_score'], 0.02);
        $this->assertSame($plain['click_decline:https://x.test/pricing']['priority_score'], $boosted['click_decline:https://x.test/pricing']['priority_score']);
        $this->assertStringContainsString('business-critical list', $boosted['click_decline:https://x.test/blog/misc']['priority_reason']);
        $this->assertStringContainsString('not inferred', $boosted['click_decline:https://x.test/pricing']['priority_reason']);
    }

    public function test_priority_bands_and_score_bounds(): void
    {
        $scorer = app(PriorityScorer::class);
        $rules = app(RuleSet::class)->effective();
        $mk = fn (float $lost, float $pct) => $this->oppFor('click_decline', $lost, $pct);
        $huge = $scorer->score($mk(500, 90), $rules);
        $mid = $scorer->score($mk(25, 30), $rules);
        $tiny = $scorer->score($mk(2, 20), $rules);
        $this->assertSame('high', $huge['priority']);
        $this->assertSame('medium', $mid['priority']);
        $this->assertSame('low', $tiny['priority']);
        foreach ([$huge, $mid, $tiny] as $r) {
            $this->assertGreaterThanOrEqual(0, $r['priority_score']);
            $this->assertLessThanOrEqual(100, $r['priority_score']);
        }
        $this->assertGreaterThan($mid['priority_score'], $huge['priority_score']);
        $this->assertGreaterThan($tiny['priority_score'], $mid['priority_score']);

        config(['seo.priority.high' => $mid['priority_score']]);
        $this->assertSame('high', $scorer->score($mk(25, 30), $rules)['priority'], 'score exactly at the threshold is included');
    }

    public function test_sparse_data_scores_safely(): void
    {
        $opp = $this->oppFor('low_ctr', 0, 0);
        $opp['current_metrics'] = ['clicks' => null, 'impressions' => null, 'ctr_pct' => null, 'position' => null];
        $r = app(PriorityScorer::class)->score($opp, app(RuleSet::class)->effective());
        $this->assertGreaterThanOrEqual(0, $r['priority_score']);
        $this->assertContains($r['priority'], ['low', 'medium', 'high']);
    }

    private function oppFor(string $type, float $lost, float $pct): array
    {
        return [
            'type' => $type, 'entity_type' => 'page', 'entity' => 'https://x.test/p', 'related_page' => null,
            'current_metrics' => ['clicks' => 10.0, 'impressions' => 800.0, 'ctr_pct' => 1.25, 'position' => 5.0],
            'previous_metrics' => [],
            'changes' => ['clicks_abs' => -$lost, 'clicks_pct' => -$pct, 'impressions_abs' => 0.0, 'impressions_pct' => 0.0, 'position_change' => 1.0],
        ];
    }
}
