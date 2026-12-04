<?php

namespace App\Http\Controllers;

use App\Exceptions\AnalysisBusyException;
use App\Http\Requests\FetchGscDataRequest;
use App\Models\ActivityLog;
use App\Models\AiRequestLog;
use App\Models\AnalysisRun;
use App\Models\Client;
use App\Services\Analysis\AnalysisPipeline;
use App\Services\Gemini\GeminiConfig;
use App\Services\Gsc\ComparisonPeriods;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Steps 26-27: Run Now (real stage tracker) and Analysis History. */
class AnalysisController extends Controller
{
    public const STAGE_LABELS = [
        'fetching' => 'Fetching Search Console data', 'validating' => 'Validating data', 'comparing' => 'Comparing periods',
        'detecting' => 'Detecting opportunities', 'generating' => 'Generating task drafts with Gemini',
    ];

    public function __construct(private AnalysisPipeline $pipeline) {}

    public function index(Request $request)
    {
        $f = $request->validate([
            'client' => ['nullable', 'integer'], 'status' => ['nullable', 'in:queued,running,completed,partial,failed'], 'trigger' => ['nullable', 'in:manual,scheduled'],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'],
        ]);
        $rows = AnalysisRun::query()->accessibleBy($request->user())->with(['client:id,name', 'user:id,name'])
            ->when($f['client'] ?? null, fn ($q, $v) => $q->where('analysis_runs.client_id', $v))
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($f['trigger'] ?? null, fn ($q, $v) => $q->where('trigger', $v))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->whereDate('analysis_runs.created_at', '>=', $v))
            ->when($f['to'] ?? null, fn ($q, $v) => $q->whereDate('analysis_runs.created_at', '<=', $v))
            ->latest('analysis_runs.id')->paginate(20)->withQueryString();

        return view('analysis.index', ['rows' => $rows, 'filters' => $f, 'clients' => Client::accessibleBy($request->user())->orderBy('name')->get(['id', 'name'])]);
    }

    public function create(Request $request)
    {
        $user = $request->user();
        $clients = Client::accessibleBy($user)->active()->with('gscConnection')->orderBy('name')->get();
        $selected = $clients->firstWhere('id', (int) $request->query('client')) ?? $clients->first();
        $periods = $request->query('current_start') ? ComparisonPeriods::fromArray($request->query()) : ComparisonPeriods::latestComplete();
        $active = $selected ? AnalysisRun::where('active_key', 'client-'.$selected->id)->first() : null;

        return view('analysis.create', [
            'clients' => $clients, 'selected' => $selected, 'periods' => $periods, 'active' => $active,
            'geminiReason' => app(GeminiConfig::class)->notReadyReason(),
        ]);
    }

    public function store(FetchGscDataRequest $request): RedirectResponse
    {
        $client = Client::findOrFail($request->integer('client_id'));
        $options = ['use_stored' => $request->boolean('use_stored'), 'include_query_pages' => $request->boolean('include_query_pages')];

        try {
            $run = $this->pipeline->start($client, $request->periods(), $request->input('search_type'), $request->user(), 'manual', $options);
        } catch (AnalysisBusyException $e) {
            return redirect()->route('analysis.show', $e->run)->with('warning', 'An analysis is already running for this client; showing it instead of starting another.');
        } catch (\InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('analysis.show', $run)->with('autostart', true);
    }

    public function show(Request $request, AnalysisRun $run)
    {
        $this->authorize('view', $run->client);
        $run->load(['client', 'user']);

        return view('analysis.show', [
            'run' => $run,
            'stages' => $this->stageView($run),
            'opportunities' => $run->opportunities()->orderBy('rank')->orderByDesc('priority_score')->limit(50)->get(),
            'tasks' => $run->tasks()->get(),
            'aiLogs' => AiRequestLog::where('analysis_run_id', $run->id)->latest('id')->limit(25)->get(),
            'activity' => ActivityLog::with('user:id,name')->where('subject_type', 'AnalysisRun')->where('subject_id', $run->id)->latest('id')->limit(30)->get(),
            'terminal' => $this->pipeline->isTerminal($run),
            'autostart' => session('autostart', false),
            'canRun' => $request->user()->can('fetchData', $run->client),
            'canRetry' => in_array($run->status, ['failed', 'partial'], true) && $run->retry_count < config('analysis.max_run_retries'),
            'stageLabels' => self::STAGE_LABELS,
        ]);
    }

    /** One bounded unit of real work; the browser calls this repeatedly and renders the returned real state. */
    public function advance(Request $request, AnalysisRun $run): JsonResponse
    {
        $this->authorize('fetchData', $run->client);
        @set_time_limit(120);
        $run = $this->pipeline->advance($run);

        return response()->json($this->state($run));
    }

    public function retry(Request $request, AnalysisRun $run): RedirectResponse
    {
        $this->authorize('fetchData', $run->client);
        try {
            $this->pipeline->retry($run, $request->user());
        } catch (AnalysisBusyException $e) {
            return redirect()->route('analysis.show', $e->run)->with('warning', 'Another analysis is already active for this client.');
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('analysis.show', $run)->with('autostart', true);
    }

    private function state(AnalysisRun $run): array
    {
        [$tone, $label] = \App\Support\Format::analysisStatus($run->status, $run->stage);

        return [
            'status' => $run->status, 'stage' => $run->stage, 'terminal' => $this->pipeline->isTerminal($run),
            'badge' => ['tone' => $tone, 'label' => $label], 'stages' => $this->stageView($run),
            'opportunities' => $run->opportunities_count, 'tasks' => $run->tasks_generated, 'error' => $run->error_summary,
        ];
    }

    /** Real per-stage state taken from the stored stage record (never inferred or animated). */
    private function stageView(AnalysisRun $run): array
    {
        $recorded = $run->summary['stages'] ?? [];
        $failed = $run->status === 'failed' ? ($run->summary['failed_stage'] ?? $run->stage) : null;
        $out = [];
        foreach (config('analysis.stages') as $s) {
            $r = $recorded[$s] ?? null;
            $status = match (true) {
                $failed === $s => 'failed',
                $r && ($r['status'] ?? '') !== 'running' => $r['status'],
                $r => 'running',
                default => 'pending',
            };
            $secs = ($r['started_at'] ?? null) && ($r['finished_at'] ?? null) ? (int) \Carbon\Carbon::parse($r['started_at'])->diffInSeconds(\Carbon\Carbon::parse($r['finished_at']), true) : null;
            $out[] = ['key' => $s, 'label' => self::STAGE_LABELS[$s], 'status' => $status, 'note' => $r['note'] ?? null, 'seconds' => $secs];
        }

        return $out;
    }
}
