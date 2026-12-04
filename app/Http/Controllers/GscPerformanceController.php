<?php

namespace App\Http\Controllers;

use App\Exceptions\GscException;
use App\Http\Requests\FetchGscDataRequest;
use App\Models\Client;
use App\Models\GscFetchRun;
use App\Services\CurrentClient;
use App\Services\Gsc\ComparisonPeriods;
use App\Services\Gsc\DateRangeValidator;
use App\Services\Gsc\GscCollector;
use App\Services\Gsc\GscExporter;
use App\Services\Gsc\PerformanceReader;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class GscPerformanceController extends Controller
{
    public function index(Request $request, CurrentClient $current, PerformanceReader $reader, DateRangeValidator $validator)
    {
        $client = $current->resolve($request, $request->user());
        $searchType = in_array($request->query('search_type'), config('gsc.search_types'), true) ? $request->query('search_type') : config('gsc.default_search_type');
        $tab = $request->query('tab') === 'queries' ? 'queries' : 'pages';

        $periods = $request->query('current_start')
            ? ComparisonPeriods::fromArray($request->query())
            : ComparisonPeriods::latestComplete();
        $dateErrors = $request->query('current_start') ? $validator->errors($periods) : [];

        $data = ['client' => $client, 'periods' => $periods, 'searchType' => $searchType, 'tab' => $tab, 'dateErrors' => $dateErrors,
            'run' => null, 'totals' => null, 'daily' => null, 'rows' => null, 'latestFinal' => DateRangeValidator::latestFinalDate()->toDateString()];

        if ($client && ! $dateErrors) {
            $this->authorize('view', $client);
            $run = $reader->latestRun($client, $periods, $searchType);
            if ($run) {
                $filters = $request->only(['search', 'min_impressions', 'presence', 'sort', 'dir']);
                $data['totals'] = $reader->totals($run);
                $data['daily'] = $reader->daily($run);
                $data['rows'] = $reader->entities($run, $tab, $filters);
                $data['sort'] = $request->query('sort', 'cur_clicks');
                $data['dir'] = $request->query('dir') === 'asc' ? 'asc' : 'desc';
                $data['dailyRows'] = $reader->dailyRows($run);
                $data['run'] = $run;
            }
            $data['lastRun'] = GscFetchRun::where('client_id', $client->id)->latest('id')->first();
        }

        return view('gsc.performance', $data);
    }

    public function fetch(FetchGscDataRequest $request, GscCollector $collector): RedirectResponse
    {
        $client = Client::findOrFail($request->integer('client_id'));
        @set_time_limit(300);

        $back = route('gsc.performance', $request->only(['search_type', 'current_start', 'current_end', 'previous_start', 'previous_end']) + ['client' => $client->id]);

        try {
            $run = $collector->collect($client, $request->periods(), $request->input('search_type'), $request->user(), 'manual', $request->boolean('include_query_pages'));
        } catch (GscException $e) {
            return redirect($back)->with('error', 'Fetch failed: '.$e->getMessage());
        } catch (\InvalidArgumentException $e) {
            return redirect($back)->with('error', $e->getMessage());
        }

        $flash = match ($run->status) {
            GscFetchRun::STATUS_COMPLETED => ['status', 'Data fetched and stored as snapshot #'.$run->id.'.'],
            GscFetchRun::STATUS_PARTIAL => ['warning', 'Data fetched with gaps (snapshot #'.$run->id.'). See the completeness panel.'],
            default => ['error', 'Fetch failed: '.($run->error_message ?? 'no data could be collected.')],
        };

        return redirect($back)->with($flash[0], $flash[1]);
    }

    public function export(Request $request, PerformanceReader $reader, GscExporter $exporter)
    {
        $client = Client::findOrFail((int) $request->query('client'));
        $this->authorize('view', $client);
        abort_unless(in_array($type = $request->query('type'), GscExporter::TYPES, true), 422);

        $run = GscFetchRun::where('client_id', $client->id)->whereKey((int) $request->query('run'))->firstOrFail();
        abort_unless($run->hasUsableData(), 404);

        app(\App\Services\ActivityLogger::class)->log('gsc.export', 'info', "Exported {$type} (run #{$run->id})", ['type' => $type, 'run_id' => $run->id], $client, $run);

        return $exporter->download($client, $run, $type);
    }
}
