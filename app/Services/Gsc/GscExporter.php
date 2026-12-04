<?php

namespace App\Services\Gsc;

use App\Models\Client;
use App\Models\GscFetchRun;
use App\Models\GscPageData;
use App\Models\GscPropertyData;
use App\Models\GscQueryData;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** CSV export of stored source evidence: original metrics + full request metadata on every row. */
class GscExporter
{
    public const TYPES = ['pages', 'queries', 'daily', 'totals'];

    public function download(Client $client, GscFetchRun $run, string $type): StreamedResponse
    {
        $name = sprintf('gsc-%s-%s-%s-%s.csv', str($client->name)->slug(), $type, $run->current_start->format('Ymd'), $run->current_end->format('Ymd'));

        return response()->streamDownload(function () use ($client, $run, $type) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM so Excel reads UTF-8
            $dimHeader = match ($type) { 'pages' => ['page'], 'queries' => ['query', 'page'], 'daily' => ['date'], default => [] };
            fputcsv($out, array_merge(
                ['fetch_run_id', 'client', 'property', 'search_type', 'period', 'period_start', 'period_end', 'fetched_at', 'data_state'],
                $dimHeader,
                ['clicks', 'impressions', 'ctr_fraction', 'position'],
                $type === 'daily' ? ['incomplete_day'] : [],
            ));

            $meta = fn ($r) => [$run->id, $client->name, $r->property_identifier, $r->search_type, $r->period, $r->start_date->toDateString(), $r->end_date->toDateString(), $r->fetched_at->toIso8601String(), $run->data_state];
            $metrics = fn ($r) => [$r->clicks, $r->impressions, $r->ctr, $r->position];

            $query = match ($type) {
                'pages' => GscPageData::where('gsc_fetch_run_id', $run->id)->orderBy('period')->orderByDesc('clicks'),
                'queries' => GscQueryData::where('gsc_fetch_run_id', $run->id)->orderBy('period')->orderByDesc('clicks'),
                'daily' => GscPropertyData::where('gsc_fetch_run_id', $run->id)->where('granularity', 'daily')->orderBy('period')->orderBy('data_date'),
                default => GscPropertyData::where('gsc_fetch_run_id', $run->id)->where('granularity', 'total')->orderBy('period'),
            };

            $query->chunk(1000, function ($rows) use ($out, $type, $meta, $metrics) {
                foreach ($rows as $r) {
                    $dims = match ($type) {
                        'pages' => [$this->safe($r->page)],
                        'queries' => [$this->safe($r->query), $this->safe($r->page)],
                        'daily' => [$r->data_date->toDateString()],
                        default => [],
                    };
                    fputcsv($out, array_merge($meta($r), $dims, $metrics($r), $type === 'daily' ? [$r->is_incomplete ? 'yes' : 'no'] : []));
                }
            });
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Neutralise spreadsheet formula injection. */
    private function safe(?string $v): ?string
    {
        return $v !== null && $v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$v : $v;
    }
}
