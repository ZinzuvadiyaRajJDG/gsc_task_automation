<?php

namespace Tests\Feature;

use App\Exceptions\GscException;
use App\Models\GscUrlInspection;
use App\Models\SeoOpportunity;
use App\Services\Analysis\AnalysisPipeline;
use App\Services\Analysis\OpportunityDetector;
use App\Services\Analysis\RuleSet;
use App\Services\ClientDataCleaner;
use App\Services\Gemini\GeminiResponseValidator;
use App\Services\Gemini\GeminiTaskGenerator;
use App\Services\Gsc\ComparisonPeriods;
use App\Services\Gsc\UrlInspectionCollector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Google URL Inspection: bounded collection and the indexing / structured-data findings built from it. Google is a test double. */
class UrlInspectionTest extends TestCase
{
    use RefreshDatabase;

    private const ONLY_INSPECTION = ['enabled_categories' => ['indexing_issue', 'markup_issue']];

    private function rules(array $override = []): array
    {
        return array_replace(app(RuleSet::class)->effective(), $override);
    }

    private function pages(): array
    {
        return [
            'https://x.test/a' => [[10, 900, 5.0], [10, 800, 5.0]],
            'https://x.test/b' => [[10, 700, 5.0], [10, 700, 5.0]],
            'https://x.test/c' => [[10, 500, 5.0], [10, 600, 5.0]],
            'https://x.test/d' => [[10, 300, 5.0], [10, 300, 5.0]],
            'https://x.test/e' => [[10, 100, 5.0], [10, 100, 5.0]],
        ];
    }

    private function inspection(object $client, string $url, array $over = []): GscUrlInspection
    {
        return GscUrlInspection::create($over + [
            'client_id' => $client->id, 'property_identifier' => 'sc-domain:fixture.test', 'url' => $url, 'url_hash' => sha1($url),
            'verdict' => 'PASS', 'coverage_state' => 'Submitted and indexed', 'indexing_state' => 'INDEXING_ALLOWED', 'robots_txt_state' => 'ALLOWED',
            'page_fetch_state' => 'SUCCESSFUL', 'google_canonical' => $url, 'user_canonical' => $url, 'rich_verdict' => null, 'rich_items' => [], 'inspected_at' => now(),
        ]);
    }

    private function detect($run, array $override = []): array
    {
        return app(OpportunityDetector::class)->detect($run, $this->rules(self::ONLY_INSPECTION + $override));
    }

    private function byKey(array $opps): array
    {
        $out = [];
        foreach ($opps as $o) {
            $out[$o['type'].':'.$o['entity']] = $o;
        }

        return $out;
    }

    public function test_collector_inspects_only_the_most_visible_pages_and_reuses_recent_results(): void
    {
        $gsc = $this->fakeGsc();
        $client = $this->connectedClient();
        $run = $this->snapshot($client, $this->pages());
        $collector = app(UrlInspectionCollector::class);

        $first = $collector->collect($run, $this->rules(['inspect_max_pages' => 3]));
        $this->assertSame(['https://x.test/a', 'https://x.test/b', 'https://x.test/c'], $gsc->inspected, 'highest impressions first, capped by the rule');
        $this->assertSame(3, $first['checked']);
        $this->assertSame(3, GscUrlInspection::where('client_id', $client->id)->count());

        $second = $collector->collect($run, $this->rules(['inspect_max_pages' => 3]));
        $this->assertCount(3, $gsc->inspected, 'no new Google requests inside the reuse window');
        $this->assertSame(3, $second['reused']);
    }

    public function test_critical_urls_are_inspected_before_busier_pages(): void
    {
        $gsc = $this->fakeGsc();
        $run = $this->snapshot($this->connectedClient(), $this->pages());
        $rules = $this->rules(['inspect_max_pages' => 1, 'critical_urls_normalised' => [RuleSet::normaliseUrl('https://x.test/e')]]);

        app(UrlInspectionCollector::class)->collect($run, $rules);

        $this->assertSame(['https://x.test/e'], $gsc->inspected);
    }

    public function test_quota_and_time_limits_stop_inspection_with_a_recorded_gap_instead_of_failing(): void
    {
        $gsc = $this->fakeGsc();
        $run = $this->snapshot($this->connectedClient(), $this->pages());
        $gsc->beforeInspect = fn ($url, $n) => $n === 2 ? throw new GscException('Search Console quota exceeded.', 'quota', 429) : null;

        $stats = app(UrlInspectionCollector::class)->collect($run, $this->rules(['inspect_max_pages' => 5]));
        $this->assertSame(1, $stats['checked']);
        $this->assertSame('inspection_unavailable', $stats['gaps'][0]['type']);

        config(['seo.inspection.time_budget_seconds' => -1]);
        $timed = app(UrlInspectionCollector::class)->collect($run, $this->rules(['inspect_max_pages' => 5]));
        $this->assertSame('inspection_partial', $timed['gaps'][0]['type']);
    }

    public function test_indexing_problems_are_findings_but_normal_exclusions_are_not(): void
    {
        $client = $this->connectedClient();
        $pages = ['gone', 'crawled', 'fine', 'redirect', 'alternate', 'noindex', 'stale'];
        $run = $this->snapshot($client, array_combine(array_map(fn ($p) => "https://x.test/{$p}", $pages), array_fill(0, 7, [[10, 500, 5.0], [10, 500, 5.0]])));
        $this->inspection($client, 'https://x.test/gone', ['verdict' => 'FAIL', 'coverage_state' => 'Not found (404)', 'page_fetch_state' => 'NOT_FOUND']);
        $this->inspection($client, 'https://x.test/crawled', ['verdict' => 'NEUTRAL', 'coverage_state' => 'Crawled - currently not indexed']);
        $this->inspection($client, 'https://x.test/fine');
        $this->inspection($client, 'https://x.test/redirect', ['verdict' => 'NEUTRAL', 'coverage_state' => 'Page with redirect']);
        $this->inspection($client, 'https://x.test/alternate', ['verdict' => 'NEUTRAL', 'coverage_state' => 'Alternate page with proper canonical tag', 'google_canonical' => 'https://x.test/fine', 'user_canonical' => 'https://x.test/fine']);
        $this->inspection($client, 'https://x.test/noindex', ['verdict' => 'NEUTRAL', 'coverage_state' => "Excluded by 'noindex' tag", 'indexing_state' => 'BLOCKED_BY_META_TAG']);
        $this->inspection($client, 'https://x.test/stale', ['verdict' => 'FAIL', 'coverage_state' => 'Not found (404)', 'inspected_at' => now()->subDays(5)]);

        $o = $this->byKey($this->detect($run)['opportunities']);
        $keys = array_keys($o);
        sort($keys);

        $this->assertSame(['indexing_issue:https://x.test/crawled', 'indexing_issue:https://x.test/gone', 'indexing_issue:https://x.test/noindex'], $keys);
        $gone = $o['indexing_issue:https://x.test/gone'];
        $this->assertStringContainsString('404', $gone['detection_reason']);
        $this->assertStringContainsString('not a live crawl', $gone['detection_reason']);
        $this->assertSame(1.0, $gone['evidence']['inspection']['severity']);
        $this->assertSame('page', $gone['entity_type']);
        $this->assertGreaterThan($o['indexing_issue:https://x.test/crawled']['priority_score'], $gone['priority_score'], 'a hard 404 outranks "crawled, not indexed"');
    }

    public function test_structured_data_errors_are_findings_but_warnings_alone_are_not(): void
    {
        $client = $this->connectedClient();
        $run = $this->snapshot($client, [
            'https://x.test/product' => [[10, 500, 4.0], [10, 500, 4.0]],
            'https://x.test/warning-only' => [[10, 500, 4.0], [10, 500, 4.0]],
        ]);
        $this->inspection($client, 'https://x.test/product', ['rich_verdict' => 'FAIL', 'rich_items' => [['type' => 'Merchant listings', 'issues' => [
            ['severity' => 'ERROR', 'message' => 'Missing field "price"'], ['severity' => 'WARNING', 'message' => 'Missing field "gtin"'],
        ]]]]);
        $this->inspection($client, 'https://x.test/warning-only', ['rich_verdict' => 'PASS', 'rich_items' => [['type' => 'Merchant listings', 'issues' => [['severity' => 'WARNING', 'message' => 'Missing field "gtin"']]]]]);

        $o = $this->byKey($this->detect($run)['opportunities']);

        $this->assertSame(['markup_issue:https://x.test/product'], array_keys($o));
        $reason = $o['markup_issue:https://x.test/product']['detection_reason'];
        $this->assertStringContainsString('Merchant listings: Missing field "price"', $reason);
        $this->assertStringNotContainsString('gtin', $reason);
    }

    public function test_missing_inspection_results_are_reported_as_a_gap(): void
    {
        $run = $this->snapshot($this->connectedClient(), $this->pages());
        $res = $this->detect($run);

        $this->assertSame([], $res['opportunities']);
        $this->assertStringContainsString('URL Inspection', $res['gaps'][0]['message']);
    }

    public function test_analysis_asks_google_about_pages_and_creates_an_indexing_finding(): void
    {
        config(['seo.rules.enabled_categories.default' => ['indexing_issue']]);
        $gsc = $this->fakeGsc();
        $gsc->inspections['https://x.test/a'] = ['verdict' => 'FAIL', 'coverage_state' => 'Server error (5xx)', 'page_fetch_state' => 'SERVER_ERROR'];
        $client = $this->connectedClient();
        $this->snapshot($client, $this->pages(), [], [], ['current' => [50, 2500, 5.0], 'previous' => [50, 2500, 5.0]]);

        $pipeline = app(AnalysisPipeline::class);
        $run = $pipeline->runToCompletion($pipeline->start($client, ComparisonPeriods::latestComplete(), 'web', null, 'manual', ['use_stored' => true]));

        $this->assertContains('https://x.test/a', $gsc->inspected);
        $opportunity = SeoOpportunity::where('analysis_run_id', $run->id)->where('type', 'indexing_issue')->sole();
        $this->assertSame('https://x.test/a', $opportunity->entity);
        $this->assertSame(5, $run->summary['detection']['inspection']['checked']);
    }

    public function test_gemini_receives_the_inspection_facts_and_may_cite_the_canonical_url(): void
    {
        $client = $this->client();
        $o = $this->makeOpportunity($client, ['type' => 'indexing_issue', 'evidence' => ['inspection' => [
            'url' => 'https://x.test/a', 'coverage_state' => 'Duplicate without user-selected canonical', 'google_canonical' => 'https://x.test/canonical', 'problems' => ['Google treats it as a duplicate of another page'], 'severity' => 0.6,
        ]]]);

        $facts = app(GeminiTaskGenerator::class)->buildFacts($o);
        $this->assertSame('https://x.test/canonical', $facts['inspection']['google_canonical']);
        $this->assertStringContainsString('indexing problem', $facts['opportunity']['task_goal']);

        $clean = app(GeminiResponseValidator::class)->validate(json_encode([
            'opportunity_id' => $o->id, 'task_title' => 'Resolve duplicate indexing', 'finding' => 'Google chose https://x.test/canonical as the canonical for this page.',
            'opportunity_explanation' => 'The cause is not established.', 'proposed_actions' => ['Compare the two pages.'], 'verification_method' => 'Re-inspect the URL in Search Console.', 'data_gap_notes' => '',
        ]), $facts);
        $this->assertStringContainsString('https://x.test/canonical', $clean['finding']);
    }

    public function test_clearing_a_client_with_history_also_removes_its_inspection_results(): void
    {
        $client = $this->client();
        $other = $this->client();
        $this->inspection($client, 'https://x.test/a');
        $this->inspection($other, 'https://x.test/a');

        app(ClientDataCleaner::class)->clear($client, true, null);

        $this->assertSame(0, GscUrlInspection::where('client_id', $client->id)->count());
        $this->assertSame(1, GscUrlInspection::where('client_id', $other->id)->count());
    }
}
