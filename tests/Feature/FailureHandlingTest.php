<?php

namespace Tests\Feature;

use App\Models\AutomationCycle;
use App\Models\SeoOpportunity;
use App\Models\SeoTask;
use App\Services\Automation\AutomationEngine;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Step 33: Gemini failure classes under the scheduler; provider retry guidance. Gemini and Google are test doubles. */
class FailureHandlingTest extends TestCase
{
    use RefreshDatabase;

    private function at(string $local): CarbonImmutable
    {
        return CarbonImmutable::parse($local, 'Asia/Kolkata');
    }

    /** Run one scheduled cycle on Monday with the given Gemini behaviour and return the cycle. */
    private function scheduled(callable $gemini): AutomationCycle
    {
        $this->fakeGsc();
        $this->readyGemini(['retries' => 0]);
        Http::swap(new Factory);
        $gemini();
        $e = app(AutomationEngine::class);
        $e->saveSettings(['enabled' => true, 'retry_enabled' => true, 'retry_attempts' => 2, 'retry_interval_minutes' => 60], null, $this->at('2026-12-01 10:00'));
        $client = $this->connectedClient(['automation_enabled' => true]);
        $this->travelTo($this->at('2026-12-07 09:00'));
        $e->tick('cron', true, $this->at('2026-12-07 09:00'));

        return AutomationCycle::where('client_id', $client->id)->firstOrFail()->fresh();
    }

    private function needsOpportunities(AutomationCycle $cy): void
    {
        if ($cy->analysisRun->opportunities_count === 0) {
            $this->markTestSkipped('fake data produced no opportunities');
        }
    }

    public function test_invalid_gemini_key_is_permanent_keeps_evidence_and_is_not_retried(): void
    {
        $count = 0;
        $cy = $this->scheduled(function () use (&$count) {
            Http::fake(function () use (&$count) {
                $count++;

                return Http::response(['error' => ['code' => 403, 'message' => 'API key not valid. Please pass a valid API key.', 'status' => 'PERMISSION_DENIED']], 403);
            });
        });
        $this->needsOpportunities($cy);
        $this->assertSame('partial', $cy->status);
        $this->assertTrue($cy->permanent);
        $this->assertSame(1, $count, 'generation stopped after the first auth failure instead of hammering the API');
        $this->assertSame(0, SeoTask::count());
        $this->assertGreaterThan(0, SeoOpportunity::count(), 'detected opportunities stay available for a manual retry');
        $this->assertNull($cy->next_attempt_at);
        $this->assertStringNotContainsString('AIza', (string) $cy->reason);
    }

    public function test_unavailable_model_is_permanent(): void
    {
        $cy = $this->scheduled(fn () => Http::fake(['*' => Http::response(['error' => ['code' => 404, 'message' => 'models/old is not found', 'status' => 'NOT_FOUND']], 404)]));
        $this->needsOpportunities($cy);
        $this->assertSame('partial', $cy->status);
        $this->assertTrue($cy->permanent);
    }

    public function test_rate_limit_and_timeout_are_retried_later(): void
    {
        $cy = $this->scheduled(fn () => Http::fake(['*' => Http::response(['error' => ['code' => 429, 'message' => 'Resource exhausted', 'status' => 'RESOURCE_EXHAUSTED']], 429)]));
        $this->needsOpportunities($cy);
        $this->assertSame('retry_wait', $cy->status);
        $this->assertFalse($cy->permanent);
        $this->assertNotNull($cy->next_attempt_at);

    }

    public function test_network_timeout_is_a_retryable_condition(): void
    {
        $cy = $this->scheduled(fn () => Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out')));
        $this->needsOpportunities($cy);
        $this->assertSame('retry_wait', $cy->status);
        $this->assertSame(0, SeoTask::count());
    }

    public function test_empty_and_blocked_responses_never_become_tasks(): void
    {
        $cy = $this->scheduled(fn () => Http::fake(['*' => Http::response(['candidates' => [['finishReason' => 'SAFETY', 'content' => ['parts' => []]]]], 200)]));
        $this->needsOpportunities($cy);
        $this->assertSame(0, SeoTask::count());
        $this->assertNotSame('completed', $cy->status);
    }

    public function test_invalid_json_from_gemini_never_becomes_a_task(): void
    {
        $cy = $this->scheduled(fn () => Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => 'not json at all']]], 'finishReason' => 'STOP']]], 200)]));
        $this->needsOpportunities($cy);
        $this->assertSame(0, SeoTask::count());
        $this->assertNotSame('completed', $cy->status);
    }

    public function test_app_wide_missing_credentials_fail_the_run_without_marking_each_client_connection_broken(): void
    {
        $gsc = $this->fakeGsc();
        $gsc->beforeQuery = fn () => throw new \App\Exceptions\GscException('No service account key is configured (Settings → GSC Integration).', 'config');
        $client = $this->connectedClient(['automation_enabled' => true]);
        $e = app(AutomationEngine::class);
        $e->saveSettings(['enabled' => true], null, $this->at('2026-12-01 10:00'));
        $this->travelTo($this->at('2026-12-07 09:00'));
        $e->tick('cron', true, $this->at('2026-12-07 09:00'));
        $cy = AutomationCycle::where('client_id', $client->id)->firstOrFail();
        $this->assertSame('failed', $cy->status);
        $this->assertTrue($cy->permanent);
        $this->assertSame('connected', $client->gscConnection->fresh()->status, 'a missing app-wide credential says nothing about this client');

        // ...whereas Google rejecting this client's credentials does mark that connection.
        $gsc->beforeQuery = fn () => throw new \App\Exceptions\GscException('Google rejected the credentials (401).', 'auth', 401);
        $this->travelTo($this->at('2026-12-14 09:00'));
        $e->tick('cron', true, $this->at('2026-12-14 09:00'));
        $this->assertSame('revoked', $client->gscConnection->fresh()->status);
        $this->assertSame('failed', AutomationCycle::where('client_id', $client->id)->latest('id')->first()->status);
    }

    public function test_provider_retry_guidance_longer_than_a_request_can_wait_stops_in_request_retries(): void
    {
        $this->fakeGsc();
        $this->readyGemini(['retries' => 3]);
        Http::swap(new Factory);
        $n = 0;
        Http::fake(function () use (&$n) {
            $n++;

            return Http::response(['error' => ['code' => 429, 'message' => 'quota', 'status' => 'RESOURCE_EXHAUSTED', 'details' => [['@type' => 'type.googleapis.com/google.rpc.RetryInfo', 'retryDelay' => '120s']]]], 429);
        });
        $opp = $this->makeOpportunity();
        try {
            app(\App\Services\Gemini\GeminiService::class)->generate(['contents' => [['parts' => [['text' => '{}']]]]], ['client_id' => $opp->client_id, 'analysis_run_id' => $opp->analysis_run_id, 'seo_opportunity_id' => $opp->id]);
            $this->fail('expected a GeminiException');
        } catch (\App\Exceptions\GeminiException $e) {
            $this->assertSame('quota', $e->kind);
            $this->assertSame(120, $e->retryAfter);
        }
        $this->assertSame(1, $n, 'did not hold the request open or retry within the provider\'s requested pause');
    }

    public function test_retry_after_header_is_read_and_short_waits_are_honoured_within_bounds(): void
    {
        $this->readyGemini(['retries' => 2]);
        Http::swap(new Factory);
        $n = 0;
        Http::fake(function () use (&$n) {
            $n++;

            return Http::response(['error' => ['code' => 503, 'message' => 'overloaded']], 503, ['Retry-After' => '0']);
        });
        $opp = $this->makeOpportunity();
        try {
            app(\App\Services\Gemini\GeminiService::class)->generate(['contents' => [['parts' => [['text' => '{}']]]]], ['client_id' => $opp->client_id, 'analysis_run_id' => $opp->analysis_run_id, 'seo_opportunity_id' => $opp->id]);
        } catch (\App\Exceptions\GeminiException $e) {
            $this->assertSame('server', $e->kind);
            $this->assertSame(0, $e->retryAfter);
        }
        $this->assertSame(3, $n, 'bounded: the first attempt plus exactly the configured two retries');
    }
}
