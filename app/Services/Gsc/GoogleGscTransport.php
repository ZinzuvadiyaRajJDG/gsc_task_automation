<?php

namespace App\Services\Gsc;

use App\Exceptions\GscException;
use App\Models\GscConnection;
use Google\Service\Exception as GoogleServiceException;
use Google\Service\SearchConsole;
use Google\Service\SearchConsole\InspectUrlIndexRequest;
use Google\Service\SearchConsole\SearchAnalyticsQueryRequest;

/** Real transport: the official google/apiclient Search Console service. */
class GoogleGscTransport implements GscTransport
{
    public function __construct(private GoogleClientFactory $factory) {}

    public function listSites(GscConnection $connection): array
    {
        $service = $this->service($connection);

        try {
            $response = $service->sites->listSites();
        } catch (\Throwable $e) {
            throw $this->translate($e);
        }

        return collect($response->getSiteEntry() ?? [])
            ->map(fn ($s) => ['siteUrl' => $s->getSiteUrl(), 'permissionLevel' => $s->getPermissionLevel()])
            ->values()->all();
    }

    public function query(GscConnection $connection, string $property, array $body): array
    {
        $service = $this->service($connection);

        $request = new SearchAnalyticsQueryRequest;
        $request->setStartDate($body['startDate']);
        $request->setEndDate($body['endDate']);
        $request->setDimensions($body['dimensions']);
        $request->setSearchType($body['type']);
        $request->setRowLimit($body['rowLimit']);
        $request->setStartRow($body['startRow']);
        $request->setDataState($body['dataState']);

        try {
            $response = $service->searchanalytics->query($property, $request);
        } catch (\Throwable $e) {
            throw $this->translate($e);
        }

        $rows = collect($response->getRows() ?? [])->map(fn ($r) => [
            'keys' => $r->getKeys() ?? [],
            'clicks' => (int) round($r->getClicks()),
            'impressions' => (int) round($r->getImpressions()),
            'ctr' => (float) $r->getCtr(),
            'position' => (float) $r->getPosition(),
        ])->all();

        $meta = $response->getMetadata();

        return [
            'rows' => $rows,
            'aggregation' => $response->getResponseAggregationType(),
            'first_incomplete_date' => $meta ? $meta->getFirstIncompleteDate() : null,
        ];
    }

    public function inspectUrl(GscConnection $connection, string $property, string $url): array
    {
        $service = $this->service($connection);

        $request = new InspectUrlIndexRequest;
        $request->setInspectionUrl($url);
        $request->setSiteUrl($property);
        $request->setLanguageCode('en-US');

        try {
            $response = $service->urlInspection_index->inspect($request);
        } catch (\Throwable $e) {
            throw $this->translate($e);
        }

        $result = $response->getInspectionResult();
        $index = $result?->getIndexStatusResult();
        $rich = $result?->getRichResultsResult();

        $items = collect($rich?->getDetectedItems() ?? [])->map(fn ($d) => [
            'type' => $d->getRichResultType(),
            'issues' => collect($d->getItems() ?? [])->flatMap(fn ($i) => $i->getIssues() ?? [])
                ->map(fn ($issue) => ['severity' => $issue->getSeverity(), 'message' => $issue->getIssueMessage()])->values()->all(),
        ])->values()->all();

        return [
            'verdict' => $index?->getVerdict(),
            'coverage_state' => $index?->getCoverageState(),
            'indexing_state' => $index?->getIndexingState(),
            'robots_txt_state' => $index?->getRobotsTxtState(),
            'page_fetch_state' => $index?->getPageFetchState(),
            'last_crawl_time' => $index?->getLastCrawlTime(),
            'google_canonical' => $index?->getGoogleCanonical(),
            'user_canonical' => $index?->getUserCanonical(),
            'rich_verdict' => $rich?->getVerdict(),
            'rich_items' => $items,
        ];
    }

    private function service(GscConnection $connection): SearchConsole
    {
        try {
            return new SearchConsole($this->factory->forConnection($connection));
        } catch (GscException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw $this->translate($e);
        }
    }

    public function translate(\Throwable $e): GscException
    {
        if ($e instanceof GscException) {
            return $e;
        }

        $status = $e instanceof GoogleServiceException ? (int) $e->getCode() : null;
        $msg = $this->cleanMessage($e);

        if ($e instanceof GoogleServiceException) {
            $reason = $e->getErrors()[0]['reason'] ?? '';

            return match (true) {
                $status === 401 => new GscException('Google rejected the credentials (401). '.$msg, 'auth', $status, $e),
                $status === 403 && in_array($reason, ['rateLimitExceeded', 'userRateLimitExceeded', 'quotaExceeded', 'dailyLimitExceeded'], true) => new GscException('Search Console quota exceeded. '.$msg, 'quota', $status, $e),
                $status === 403 => new GscException('Permission denied for this property (403). '.$msg, 'permission', $status, $e),
                $status === 404 => new GscException('Property not found or not accessible (404). '.$msg, 'permission', $status, $e),
                $status === 400 => new GscException('Invalid Search Console request (400). '.$msg, 'invalid', $status, $e),
                $status === 429 => new GscException('Search Console rate limit hit (429). '.$msg, 'quota', $status, $e),
                $status >= 500 => new GscException('Search Console service error ('.$status.'). '.$msg, 'transient', $status, $e),
                default => new GscException($msg, 'transient', $status, $e),
            };
        }

        return new GscException($msg, 'transient', null, $e);
    }

    /** Google error bodies are JSON; surface only the human message (no tokens/headers). */
    private function cleanMessage(\Throwable $e): string
    {
        $raw = $e->getMessage();
        $decoded = json_decode($raw, true);
        $msg = is_array($decoded) ? ($decoded['error']['message'] ?? ($decoded['error_description'] ?? $raw)) : $raw;

        return mb_substr(preg_replace('/(Bearer\s+)[A-Za-z0-9._\-]+/', '$1[redacted]', (string) $msg), 0, 300);
    }
}
