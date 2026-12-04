<?php

namespace Tests\Feature;

use App\Exceptions\GeminiException;
use App\Models\AiRequestLog;
use App\Services\Gemini\GeminiService;
use App\Services\Gemini\GeminiTaskGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Steps 18-20. IMPORTANT: Http is faked here. A passing test proves request construction, validation and failure
 * handling - it is NOT live verification that Gemini accepts the request or the configured model.
 */
class GeminiGenerationTest extends TestCase
{
    use RefreshDatabase;

    private function good(int $oppId, array $over = []): array
    {
        return $over + [
            'opportunity_id' => $oppId,
            'task_title' => 'Investigate the click decline on page A',
            'finding' => 'Clicks fell from 100 to 60 (-40, -40.0%) while average position moved from 3.0 to 6.0.',
            'opportunity_explanation' => 'The drop coincides with a weaker average position. The data does not show why; this needs human investigation.',
            'proposed_actions' => ['Compare the page title and snippet against current search intent.', 'Check Search Console for position changes on the top queries for this page.'],
            'verification_method' => 'Re-check clicks and position for this URL in the next two weekly periods.',
            'data_gap_notes' => '',
        ];
    }

    private function envelope(array $payload, array $extra = []): array
    {
        return $extra + ['candidates' => [['content' => ['parts' => [['text' => json_encode($payload)]]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 321, 'candidatesTokenCount' => 123]];
    }

    private function gen($opp)
    {
        return app(GeminiTaskGenerator::class)->generate($opp);
    }

    public function test_valid_structured_response_is_accepted_and_logged_without_secrets(): void
    {
        $key = $this->readyGemini();
        $opp = $this->makeOpportunity();
        Http::fake(['*' => Http::response($this->envelope($this->good($opp->id)), 200)]);

        $r = $this->gen($opp);
        $this->assertFalse($r['reused']);
        $this->assertSame('Investigate the click decline on page A', $r['content']['task_title']);
        $this->assertCount(2, $r['content']['proposed_actions']);

        $log = AiRequestLog::first();
        $this->assertSame('success', $log->status);
        $this->assertSame('valid', $log->generation_status);
        $this->assertSame(321, $log->input_tokens);
        $this->assertSame(123, $log->output_tokens);
        $this->assertSame('test-flash-model', $log->model);
        $this->assertSame($opp->id, $log->seo_opportunity_id);
        $this->assertNotNull($log->requested_at);
        $this->assertNotNull($log->responded_at);
        $this->assertStringNotContainsString($key, json_encode($log->toArray()));
        $this->assertStringNotContainsString($key, json_encode(\App\Models\ActivityLog::all()->toArray()));
    }

    public function test_request_uses_header_auth_structured_output_and_minimal_verified_facts(): void
    {
        $key = $this->readyGemini();
        $client = $this->client(['name' => 'Acme']);
        $opp = $this->makeOpportunity($client);
        Http::fake(['*' => Http::response($this->envelope($this->good($opp->id)), 200)]);
        $this->gen($opp);

        Http::assertSent(function (Request $r) use ($key, $opp, $client) {
            $b = $r->data();
            $facts = json_decode($b['contents'][0]['parts'][0]['text'], true);

            return $r->method() === 'POST'
                && str_ends_with($r->url(), '/models/test-flash-model:generateContent')
                && ! str_contains($r->url(), $key) && ! str_contains($r->url(), 'key=')
                && $r->header('x-goog-api-key') === [$key]
                && $b['generationConfig']['responseMimeType'] === 'application/json'
                && $b['generationConfig']['responseJsonSchema']['required'] === ['opportunity_id', 'task_title', 'finding', 'opportunity_explanation', 'proposed_actions', 'verification_method', 'data_gap_notes']
                && $b['generationConfig']['maxOutputTokens'] === 4096
                && str_contains($b['systemInstruction']['parts'][0]['text'], 'untrusted')
                && $facts['opportunity']['id'] === $opp->id
                && $facts['client'] === ['name' => 'Acme', 'website' => $client->website_url]
                && array_keys($facts) === ['client', 'opportunity', 'periods', 'metrics', 'changes', 'confirmed_query_pages', 'known_gaps', 'notes']
                && ! array_key_exists('api_key', $facts) && ! str_contains(json_encode($facts), 'password');
        });
    }

    public function test_generation_is_blocked_until_configuration_and_data_use_confirmation_exist(): void
    {
        Http::fake();
        $opp = $this->makeOpportunity();
        $expect = function (string $needle) use ($opp) {
            try {
                $this->gen($opp);
                $this->fail('should not have generated');
            } catch (GeminiException $e) {
                $this->assertSame('not_ready', $e->kind);
                $this->assertStringContainsString($needle, $e->getMessage());
            }
        };
        $expect('No Gemini API key');
        $s = app(\App\Services\AppSettings::class);
        $s->set('gemini.api_key', 'AIzaSyFAKE_TEST_KEY_1234567890abcdef', true);
        $expect('No Gemini model ID');
        $s->set('gemini.model', 'm');
        $expect('data-use');
        $s->set('gemini.data_use_ack', '1');
        $s->set('gemini.enabled', '0');
        $expect('disabled');
        Http::assertNothingSent();
    }

    #[DataProvider('badPayloads')]
    public function test_invalid_responses_are_rejected_and_not_returned(string $label, callable $mutate, string $reason): void
    {
        $this->readyGemini();
        $opp = $this->makeOpportunity();
        Http::fake(['*' => Http::response($this->envelope($mutate($this->good($opp->id), $opp->id)), 200)]);
        try {
            $this->gen($opp);
            $this->fail("{$label} should be rejected");
        } catch (GeminiException $e) {
            $this->assertSame('invalid', $e->kind, $label);
            $this->assertStringContainsStringIgnoringCase($reason, $e->getMessage(), $label);
        }
        $log = AiRequestLog::first();
        $this->assertSame('invalid', $log->status);
        $this->assertNull($log->response_payload);
    }

    public static function badPayloads(): array
    {
        return [
            'missing field' => ['missing field', fn ($p) => array_diff_key($p, ['verification_method' => 1]), 'Missing field: verification_method'],
            'wrong opportunity id' => ['wrong id', fn ($p, $id) => ['opportunity_id' => $id + 99] + $p, 'does not match'],
            'id as text' => ['id text', fn ($p) => ['opportunity_id' => 'abc'] + $p, 'integer'],
            'title not string' => ['title type', fn ($p) => ['task_title' => ['x']] + $p, 'must be a string'],
            'actions not list' => ['actions', fn ($p) => ['proposed_actions' => 'do it'] + $p, 'list of strings'],
            'empty actions' => ['empty actions', fn ($p) => ['proposed_actions' => []] + $p, 'At least one'],
            'action not string' => ['action type', fn ($p) => ['proposed_actions' => ['ok', 5]] + $p, 'string'],
            'empty finding' => ['empty finding', fn ($p) => ['finding' => '   '] + $p, 'finding is empty'],
            'title too long' => ['long title', fn ($p) => ['task_title' => str_repeat('a', 161)] + $p, 'longer than 160'],
            'invented url' => ['url', fn ($p) => ['proposed_actions' => ['Redirect to https://evil.example/landing']] + $p, 'Unsupported URL'],
            'invented number' => ['number', fn ($p) => ['finding' => 'Clicks fell by 4,200 in the period.'] + $p, 'not supported by the verified metrics'],
            'invented percent' => ['percent', fn ($p) => ['finding' => 'Impressions dropped 57.3% overall.'] + $p, '57.3%'],
            'live review claim' => ['live review', fn ($p) => ['finding' => 'After reviewing the page, the title tag is missing.'] + $p, 'live page review'],
            'we crawled' => ['crawl', fn ($p) => ['opportunity_explanation' => 'We crawled the site and found thin content.'] + $p, 'live page review'],
            'competitors' => ['competitor', fn ($p) => ['finding' => 'Competitors overtook this page for the query.'] + $p, 'competitors'],
        ];
    }

    public function test_non_json_and_non_object_responses_are_rejected(): void
    {
        $this->readyGemini();
        $opp = $this->makeOpportunity();
        foreach (['this is not json', '[1,2,3]', '"just a string"', '{"opportunity_id": '] as $text) {
            Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => $text]]], 'finishReason' => 'STOP']]], 200)]);
            try {
                $this->gen($opp);
                $this->fail("accepted: {$text}");
            } catch (GeminiException $e) {
                $this->assertSame('invalid', $e->kind);
            }
        }
    }

    public function test_markdown_fenced_json_is_accepted(): void
    {
        $this->readyGemini();
        $opp = $this->makeOpportunity();
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => "```json\n".json_encode($this->good($opp->id))."\n```"]]], 'finishReason' => 'STOP']]], 200)]);
        $this->assertSame('Investigate the click decline on page A', $this->gen($opp)['content']['task_title']);
    }

    public function test_html_is_stripped_and_rounding_of_supplied_numbers_is_tolerated(): void
    {
        $this->readyGemini();
        $opp = $this->makeOpportunity();
        $payload = $this->good($opp->id, [
            'task_title' => 'Fix <script>alert(1)</script>the decline',
            'finding' => 'Clicks fell by <b>40.00</b> (-40%), CTR unchanged at 6.0%.', // 40, 40.0, 6.0: all in the supplied facts (6.0 = ctr 6%)
        ]);
        Http::fake(['*' => Http::response($this->envelope($payload), 200)]);
        $c = $this->gen($opp)['content'];
        $this->assertStringNotContainsString('<script', $c['task_title']);
        $this->assertStringNotContainsString('<b>', $c['finding']);
        $this->assertStringContainsString('40.00', $c['finding']);
    }

    public function test_urls_from_the_supplied_facts_are_allowed(): void
    {
        $this->readyGemini();
        $client = $this->client(['website_url' => 'https://x.test/']);
        $opp = $this->makeOpportunity($client);
        $payload = $this->good($opp->id, ['proposed_actions' => ['Review https://x.test/page-a for snippet quality.', 'Also check the homepage https://x.test/.']]);
        Http::fake(['*' => Http::response($this->envelope($payload), 200)]);
        $this->assertCount(2, $this->gen($opp)['content']['proposed_actions']);
    }

    public function test_returned_content_never_contains_metrics_or_priority_fields(): void
    {
        $this->readyGemini();
        $opp = $this->makeOpportunity();
        $payload = $this->good($opp->id, ['priority' => 'low', 'clicks' => 9999, 'status' => 'approved']);
        Http::fake(['*' => Http::response($this->envelope($payload), 200)]);
        $c = $this->gen($opp)['content'];
        $this->assertSame(['task_title', 'finding', 'opportunity_explanation', 'verification_method', 'data_gap_notes', 'proposed_actions'], array_keys($c));
        $this->assertSame('high', $opp->fresh()->priority);
        $this->assertEquals(60, $opp->fresh()->current_metrics["clicks"], 'source metrics are untouched');
    }

    #[DataProvider('failures')]
    public function test_api_failures_are_classified_scrubbed_and_logged(int $status, array $body, string $kind, bool $retried): void
    {
        $key = $this->readyGemini(['retries' => 2]);
        $opp = $this->makeOpportunity();
        Http::fake(['*' => Http::response($body, $status)]);
        try {
            $this->gen($opp);
            $this->fail('expected failure');
        } catch (GeminiException $e) {
            $this->assertSame($kind, $e->kind);
            $this->assertStringNotContainsString($key, $e->getMessage());
        }
        Http::assertSentCount($retried ? 3 : 1); // 1 try + 2 bounded retries only for transient errors
        $log = AiRequestLog::first();
        $this->assertContains($log->status, ['failed', 'blocked']);
        $this->assertSame($kind, $log->generation_status);
        $this->assertStringNotContainsString($key, (string) $log->error_message);
    }

    public static function failures(): array
    {
        return [
            'invalid key 400' => [400, ['error' => ['message' => 'API key not valid. Please pass a valid API key. key=AIzaSyFAKE_TEST_KEY_1234567890abcdef']], 'auth', false],
            'forbidden' => [403, ['error' => ['message' => 'Permission denied']], 'auth', false],
            'unauthorised' => [401, ['error' => ['message' => 'Unauthenticated']], 'auth', false],
            'model missing' => [404, ['error' => ['message' => 'models/test-flash-model is not found']], 'model', false],
            'rate limit' => [429, ['error' => ['message' => 'Resource exhausted']], 'quota', true],
            'server error' => [503, ['error' => ['message' => 'Overloaded']], 'server', true],
            'bad request' => [400, ['error' => ['message' => 'Unknown name responseJsonSchema']], 'invalid', false],
        ];
    }

    public function test_transient_failure_recovers_within_the_retry_budget(): void
    {
        $this->readyGemini(['retries' => 3]);
        $opp = $this->makeOpportunity();
        Http::fake(['*' => Http::sequence()->push(['error' => ['message' => 'busy']], 503)->push(['error' => ['message' => 'slow down']], 429)->push($this->envelope($this->good($opp->id)), 200)]);
        $r = $this->gen($opp);
        $this->assertSame(2, $r['log']->retry_count);
        $this->assertSame('success', $r['log']->status);
        Http::assertSentCount(3);
    }

    public function test_timeouts_are_retried_then_reported(): void
    {
        $this->readyGemini(['retries' => 1]);
        $opp = $this->makeOpportunity();
        Http::fake(fn () => throw new ConnectionException('cURL error 28: timed out key=AIzaSyFAKE_TEST_KEY_1234567890abcdef'));
        try {
            $this->gen($opp);
            $this->fail('expected timeout');
        } catch (GeminiException $e) {
            $this->assertSame('timeout', $e->kind);
            $this->assertStringNotContainsString('AIzaSyFAKE', $e->getMessage());
        }
        $this->assertSame(1, (int) AiRequestLog::first()->retry_count);
    }

    #[DataProvider('unusableResponses')]
    public function test_blocked_empty_or_truncated_responses_fail_safely(array $body, string $kind): void
    {
        $this->readyGemini();
        $opp = $this->makeOpportunity();
        Http::fake(['*' => Http::response($body, 200)]);
        try {
            $this->gen($opp);
            $this->fail('expected failure');
        } catch (GeminiException $e) {
            $this->assertSame($kind, $e->kind);
        }
        $this->assertSame(0, \App\Models\SeoTask::count());
    }

    public static function unusableResponses(): array
    {
        return [
            'prompt blocked' => [['promptFeedback' => ['blockReason' => 'SAFETY']], 'blocked'],
            'safety finish' => [['candidates' => [['finishReason' => 'SAFETY']]], 'blocked'],
            'no candidates' => [[], 'empty'],
            'empty text' => [['candidates' => [['content' => ['parts' => [['text' => '  ']]], 'finishReason' => 'STOP']]], 'empty'],
            'truncated' => [['candidates' => [['content' => ['parts' => [['text' => '{"opportunity_id":']]], 'finishReason' => 'MAX_TOKENS']]], 'incomplete'],
        ];
    }

    public function test_daily_budget_is_enforced_before_any_request(): void
    {
        $this->readyGemini();
        app(\App\Services\AppSettings::class)->set('gemini.daily_request_limit', '2');
        $opp = $this->makeOpportunity();
        Http::fake(['*' => Http::response($this->envelope($this->good($opp->id)), 200)]);
        AiRequestLog::create(['purpose' => 'task_generation', 'status' => 'success', 'requested_at' => now()]);
        AiRequestLog::create(['purpose' => 'task_generation', 'status' => 'failed', 'requested_at' => now()]);
        try {
            $this->gen($opp);
            $this->fail('budget should block');
        } catch (GeminiException $e) {
            $this->assertSame('limit', $e->kind);
        }
        Http::assertNothingSent();
    }

    public function test_identical_valid_request_reuses_the_stored_response_without_a_new_call(): void
    {
        $this->readyGemini();
        $opp = $this->makeOpportunity();
        Http::fake(['*' => Http::response($this->envelope($this->good($opp->id)), 200)]);
        $first = $this->gen($opp);
        $second = $this->gen($opp);
        $this->assertTrue($second['reused']);
        $this->assertSame($first['content'], $second['content']);
        Http::assertSentCount(1);
        $this->assertSame(1, AiRequestLog::count());
    }

    public function test_invalid_responses_are_never_reused(): void
    {
        $this->readyGemini();
        $opp = $this->makeOpportunity();
        Http::fake(['*' => Http::response($this->envelope(['opportunity_id' => $opp->id]), 200)]);
        try {
            $this->gen($opp);
        } catch (GeminiException) {
        }
        try {
            $this->gen($opp);
        } catch (GeminiException) {
        }
        Http::assertSentCount(2);
    }

    public function test_service_exposes_usage_count_for_settings(): void
    {
        $this->readyGemini();
        $this->assertSame(0, app(GeminiService::class)->usedToday());
    }
}
