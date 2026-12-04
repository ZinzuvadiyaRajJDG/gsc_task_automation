<?php

namespace Tests;

use App\Models\Client;
use App\Models\GscConnection;
use App\Models\User;
use App\Services\Gsc\GscTransport;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\FakeGscTransport;

abstract class TestCase extends BaseTestCase
{
    protected FakeGscTransport $gsc;

    protected function setUp(): void
    {
        parent::setUp();
        config(['gsc.retry_backoff_ms' => [0, 0]]);
    }

    /** Swap the real Google transport for the test double. */
    protected function fakeGsc(): FakeGscTransport
    {
        $this->gsc = new FakeGscTransport;
        $this->app->instance(GscTransport::class, $this->gsc);

        return $this->gsc;
    }

    protected function admin(array $attrs = []): User
    {
        return User::factory()->create($attrs + ['role' => User::ROLE_ADMIN]);
    }

    protected function member(array $attrs = []): User
    {
        return User::factory()->create($attrs + ['role' => User::ROLE_MEMBER]);
    }

    protected function client(array $attrs = []): Client
    {
        static $n = 0;
        $n++;

        return Client::create($attrs + [
            'name' => "Client {$n}", 'website_url' => "https://client{$n}.example/", 'website_host' => "client{$n}.example",
            'status' => Client::STATUS_ACTIVE,
        ]);
    }

    protected function connectedClient(array $attrs = [], string $property = 'sc-domain:fixture.test'): Client
    {
        $client = $this->client($attrs);
        GscConnection::create([
            'client_id' => $client->id, 'auth_type' => 'service_account', 'status' => 'connected',
            'property_identifier' => $property, 'permission_level' => 'siteOwner', 'connected_at' => now(),
        ]);
        $client->update(['gsc_property' => $property]);

        return $client->fresh('gscConnection');
    }

    /**
     * Insert an exact, hand-written GSC snapshot (no generator) so analysis tests assert known numbers.
     * $pages/$queries: [label => [cur(clicks,impr,pos) | null, prev(clicks,impr,pos) | null]]
     * $queryPages: [[query, page, clicks, impressions, position]] (current period only).
     * $totals: ['current' => [clicks, impr, pos], 'previous' => [...]]
     */
    protected function snapshot(Client $client, array $pages = [], array $queries = [], array $queryPages = [], ?array $totals = null, bool $complete = true, ?\App\Services\Gsc\ComparisonPeriods $p = null): \App\Models\GscFetchRun
    {
        $p ??= \App\Services\Gsc\ComparisonPeriods::latestComplete();
        $property = $client->gscConnection?->property_identifier ?? 'sc-domain:fixture.test';
        $run = \App\Models\GscFetchRun::create([
            'client_id' => $client->id, 'gsc_connection_id' => $client->gscConnection?->id, 'trigger' => 'manual', 'property_identifier' => $property,
            'search_type' => 'web', 'current_start' => $p->currentStart, 'current_end' => $p->currentEnd, 'previous_start' => $p->previousStart, 'previous_end' => $p->previousEnd,
            'status' => 'completed', 'data_state' => 'all', 'completeness' => ['is_complete' => $complete], 'data_gaps' => [], 'stats' => [], 'started_at' => now(), 'finished_at' => now(),
        ]);
        $base = fn (string $period) => ['client_id' => $client->id, 'gsc_fetch_run_id' => $run->id, 'property_identifier' => $property, 'search_type' => 'web', 'period' => $period,
            'start_date' => $period === 'current' ? $p->currentStart : $p->previousStart, 'end_date' => $period === 'current' ? $p->currentEnd : $p->previousEnd, 'fetched_at' => now(), 'created_at' => now(), 'updated_at' => now()];
        $row = fn (array $v) => ['clicks' => $v[0], 'impressions' => $v[1], 'position' => $v[2], 'ctr' => $v[1] ? $v[0] / $v[1] : 0];
        foreach ($pages as $label => $pp) {
            foreach (['current' => $pp[0], 'previous' => $pp[1]] as $period => $v) {
                $v && \DB::table('gsc_page_data')->insert($base($period) + $row($v) + ['page' => $label, 'page_hash' => sha1($label)]);
            }
        }
        foreach ($queries as $label => $pp) {
            foreach (['current' => $pp[0], 'previous' => $pp[1]] as $period => $v) {
                $v && \DB::table('gsc_query_data')->insert($base($period) + $row($v) + ['query' => $label, 'query_hash' => sha1($label), 'page' => null, 'page_hash' => '']);
            }
        }
        foreach ($queryPages as [$q, $page, $c, $i, $pos]) {
            \DB::table('gsc_query_data')->insert($base('current') + $row([$c, $i, $pos]) + ['query' => $q, 'query_hash' => sha1($q), 'page' => $page, 'page_hash' => sha1($page)]);
        }
        foreach ($totals ?? [] as $period => $v) {
            \DB::table('gsc_property_data')->insert($base($period) + $row($v) + ['granularity' => 'total', 'row_key' => 'total', 'data_date' => null, 'is_incomplete' => false]);
        }

        return $run;
    }

    /** Configure Gemini as an administrator would (fake key/model, data-use confirmed). Real calls are always faked in tests. */
    protected function readyGemini(array $over = []): string
    {
        $key = 'AIzaSyFAKE_TEST_KEY_1234567890abcdef';
        $s = app(\App\Services\AppSettings::class);
        $s->set('gemini.api_key', $key, true);
        $s->set('gemini.model', $over['model'] ?? 'test-flash-model');
        $s->set('gemini.enabled', '1');
        $s->set('gemini.data_use_ack', '1');
        $s->set('gemini.max_retries', (string) ($over['retries'] ?? 2));
        $s->set('gemini.timeout', '30');
        config(['gemini.retry_backoff_ms' => [0, 0, 0, 0, 0]]);

        return $key;
    }

    /** A persisted, scored opportunity with metrics derived by the comparison engine. */
    protected function makeOpportunity(?Client $client = null, array $over = [], ?\App\Models\AnalysisRun $run = null): \App\Models\SeoOpportunity
    {
        $client ??= $this->client();
        $p = \App\Services\Gsc\ComparisonPeriods::latestComplete();
        $run ??= \App\Models\AnalysisRun::create(['client_id' => $client->id, 'current_start' => $p->currentStart, 'current_end' => $p->currentEnd, 'previous_start' => $p->previousStart, 'previous_end' => $p->previousEnd, 'status' => 'running', 'stage' => 'generating']);
        $entity = $over['entity'] ?? 'https://x.test/page-a';
        $cmp = \App\Services\Analysis\Comparison::compare(['clicks' => 60, 'impressions' => 1000, 'position' => 6.0], ['clicks' => 100, 'impressions' => 1000, 'position' => 3.0]);

        return \App\Models\SeoOpportunity::create($over + [
            'client_id' => $client->id, 'analysis_run_id' => $run->id, 'type' => 'click_decline', 'entity_type' => 'page', 'entity' => $entity, 'entity_hash' => sha1($entity),
            'current_metrics' => $cmp['current'], 'previous_metrics' => $cmp['previous'], 'changes' => $cmp['changes'], 'priority' => 'high', 'priority_score' => 62.5,
            'priority_reason' => 'test', 'detection_reason' => 'Clicks fell from 100 to 60 (-40 clicks, -40.0%).', 'evidence' => ['source' => ['gsc_fetch_run_id' => null]],
            'status' => 'detected', 'dedupe_key' => sha1($client->id.'|click_decline|page|'.$entity),
            'current_start' => $p->currentStart, 'current_end' => $p->currentEnd, 'previous_start' => $p->previousStart, 'previous_end' => $p->previousEnd,
        ]);
    }
}
