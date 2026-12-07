<?php

namespace App\Services\Gsc;

use App\Exceptions\GscException;
use App\Models\GscFetchRun;
use App\Models\GscUrlInspection;
use App\Services\Analysis\RuleSet;
use Illuminate\Support\Carbon;

/**
 * Asks Google's URL Inspection API about the most important pages of one snapshot so indexing and structured-data
 * problems can become tasks without waiting for Google's notification emails.
 *
 * Bounded on purpose: at most `inspect_max_pages` URLs per run, a wall-clock budget (shared hosting), results reused
 * for `reuse_hours` (Google allows about 2,000 inspections per day per site), and any failure becomes a recorded data
 * gap, never a failed analysis.
 */
class UrlInspectionCollector
{
    public function __construct(private PerformanceReader $reader, private GscTransport $transport) {}

    /**
     * @return array{checked:int,reused:int,failed:int,gaps:array<int,array{type:string,message:string}>}
     */
    public function collect(GscFetchRun $fetch, array $rules): array
    {
        $stats = ['checked' => 0, 'reused' => 0, 'failed' => 0, 'gaps' => []];
        $connection = $fetch->client?->gscConnection;
        $max = (int) ($rules['inspect_max_pages'] ?? 0);
        if (! $connection || $max < 1) {
            return $stats;
        }

        $budget = (int) config('seo.inspection.time_budget_seconds');
        $reuseFrom = now()->subHours((int) config('seo.inspection.reuse_hours'));
        $started = microtime(true);
        $consecutiveFailures = 0;
        $stopped = null;

        foreach ($this->urlsToInspect($fetch, $rules, $max) as $url) {
            $hash = sha1($url);
            $existing = GscUrlInspection::where('client_id', $fetch->client_id)->where('url_hash', $hash)->first();
            if ($existing && $existing->inspected_at->gte($reuseFrom)) {
                $stats['reused']++;

                continue;
            }
            if (microtime(true) - $started > $budget) {
                $stopped = 'time';
                break;
            }

            try {
                $r = $this->transport->inspectUrl($connection, $fetch->property_identifier, $url);
            } catch (GscException $e) {
                if (in_array($e->kind, ['quota', 'auth', 'permission'], true)) {
                    $stopped = $e->kind;
                    $stats['gaps'][] = ['type' => 'inspection_unavailable', 'message' => 'URL inspection stopped: '.$e->getMessage()];
                    break;
                }
                $stats['failed']++;
                if (++$consecutiveFailures >= 3) {
                    $stopped = 'errors';
                    $stats['gaps'][] = ['type' => 'inspection_unavailable', 'message' => 'URL inspection stopped after three failures in a row: '.$e->getMessage()];
                    break;
                }

                continue;
            }
            $consecutiveFailures = 0;
            $stats['checked']++;

            GscUrlInspection::updateOrCreate(['client_id' => $fetch->client_id, 'url_hash' => $hash], [
                'property_identifier' => $fetch->property_identifier, 'url' => $url,
                'verdict' => $r['verdict'], 'coverage_state' => $r['coverage_state'], 'indexing_state' => $r['indexing_state'],
                'robots_txt_state' => $r['robots_txt_state'], 'page_fetch_state' => $r['page_fetch_state'],
                'last_crawl_at' => $r['last_crawl_time'] ? Carbon::parse($r['last_crawl_time']) : null,
                'google_canonical' => $r['google_canonical'], 'user_canonical' => $r['user_canonical'],
                'rich_verdict' => $r['rich_verdict'], 'rich_items' => $r['rich_items'], 'inspected_at' => now(),
            ]);
        }

        if ($stopped === 'time') {
            $stats['gaps'][] = ['type' => 'inspection_partial', 'message' => "URL inspection stopped after {$budget} seconds; {$stats['checked']} page(s) were checked this run and the rest will be checked next time."];
        }
        if ($stats['failed'] > 0 && $stopped !== 'errors') {
            $stats['gaps'][] = ['type' => 'inspection_partial', 'message' => "{$stats['failed']} page(s) could not be inspected (Google returned an error for them)."];
        }

        return $stats;
    }

    /**
     * Business-critical pages first, then the pages with the most search impressions in either period.
     *
     * @return array<int,string>
     */
    private function urlsToInspect(GscFetchRun $fetch, array $rules, int $max): array
    {
        $labels = $this->reader->entityQuery($fetch, 'pages', [])
            ->reorder()->orderByRaw('GREATEST(COALESCE(cur_impressions, 0), COALESCE(prev_impressions, 0)) desc')->orderBy('label')
            ->limit($max * 5)->pluck('label')->all();

        $critical = array_flip($rules['critical_urls_normalised'] ?? []);
        usort($labels, fn ($a, $b) => isset($critical[RuleSet::normaliseUrl($b)]) <=> isset($critical[RuleSet::normaliseUrl($a)]));

        return array_slice($labels, 0, $max);
    }
}
