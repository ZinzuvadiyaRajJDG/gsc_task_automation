<?php

namespace App\Services;

use App\Models\AnalysisRun;
use App\Models\Client;
use App\Models\GscFetchRun;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Administrator tool: clear one client's generated SEO work so the next analysis starts fresh.
 *
 * Always removes the client's tasks (their reviews and activity cascade) and SEO opportunities. With
 * $includeHistory it also removes the client's analysis history, stored Search Console snapshots and the
 * time-tracking rows tied to those analyses. The client itself, its Search Console connection, its users and its
 * rule overrides are never touched. Audit records (activity log, AI request log) are kept.
 */
class ClientDataCleaner
{
    public function __construct(private ActivityLogger $log) {}

    /**
     * What a clear would remove for this client.
     *
     * @return array{tasks:int, opportunities:int, analyses:int, fetches:int, gsc_rows:int}
     */
    public function summary(Client $client): array
    {
        $rows = 0;
        foreach (['gsc_page_data', 'gsc_query_data', 'gsc_property_data', 'gsc_url_inspections'] as $table) {
            $rows += DB::table($table)->where('client_id', $client->id)->count();
        }

        return [
            'tasks' => DB::table('seo_tasks')->where('client_id', $client->id)->count(),
            'opportunities' => DB::table('seo_opportunities')->where('client_id', $client->id)->count(),
            'analyses' => DB::table('analysis_runs')->where('client_id', $client->id)->count(),
            'fetches' => DB::table('gsc_fetch_runs')->where('client_id', $client->id)->count(),
            'gsc_rows' => $rows,
        ];
    }

    /** A reason the client cannot be cleared right now, or null when it can. */
    public function busyReason(Client $client): ?string
    {
        if (AnalysisRun::where('active_key', 'client-'.$client->id)->exists()) {
            return 'An analysis is running for this client. Wait for it to finish (or fail) before clearing its data.';
        }
        if (GscFetchRun::where('client_id', $client->id)->whereNotNull('active_key')->exists()) {
            return 'A Search Console fetch is running for this client. Wait for it to finish before clearing its data.';
        }

        return null;
    }

    /**
     * Delete the client's data in one transaction, children before parents.
     *
     * @return array{tasks:int, opportunities:int, analyses:int, fetches:int, gsc_rows:int}
     */
    public function clear(Client $client, bool $includeHistory, ?User $by): array
    {
        $deleted = ['tasks' => 0, 'opportunities' => 0, 'analyses' => 0, 'fetches' => 0, 'gsc_rows' => 0];

        DB::transaction(function () use ($client, $includeHistory, &$deleted) {
            $deleted['tasks'] = DB::table('seo_tasks')->where('client_id', $client->id)->delete();
            $deleted['opportunities'] = DB::table('seo_opportunities')->where('client_id', $client->id)->delete();

            if (! $includeHistory) {
                return;
            }

            $runIds = DB::table('analysis_runs')->where('client_id', $client->id)->pluck('id');
            DB::table('time_tracking')->where('client_id', $client->id)->whereIn('analysis_run_id', $runIds)->delete();
            foreach (['gsc_page_data', 'gsc_query_data', 'gsc_property_data', 'gsc_url_inspections'] as $table) {
                $deleted['gsc_rows'] += DB::table($table)->where('client_id', $client->id)->delete();
            }
            $deleted['fetches'] = DB::table('gsc_fetch_runs')->where('client_id', $client->id)->delete();
            $deleted['analyses'] = DB::table('analysis_runs')->where('client_id', $client->id)->delete();
            $client->forceFill(['last_data_fetch_at' => null, 'last_analysis_at' => null])->save();
        });

        $this->log->log(
            'client.data_cleared', 'success',
            "Cleared {$client->name}: {$deleted['tasks']} task(s), {$deleted['opportunities']} opportunity(ies)".($includeHistory ? ", {$deleted['analyses']} analysis run(s), {$deleted['fetches']} Search Console fetch(es)" : ''),
            $deleted + ['include_history' => $includeHistory], $client, null, $by?->id,
        );

        return $deleted;
    }
}
