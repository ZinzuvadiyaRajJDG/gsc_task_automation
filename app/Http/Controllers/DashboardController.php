<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\AnalysisRun;
use App\Models\Client;
use App\Models\GscConnection;
use App\Models\GscFetchRun;
use App\Models\SeoOpportunity;
use App\Models\SeoTask;
use App\Services\CurrentClient;
use App\Services\Gsc\PerformanceReader;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __invoke(Request $request, CurrentClient $current, PerformanceReader $reader)
    {
        $user = $request->user();
        $clients = Client::accessibleBy($user)->with('gscConnection')->orderBy('name')->get();
        $ids = $clients->pluck('id');

        $selected = $current->resolve($request, $user);

        // Latest usable snapshot for the selected client (any dates) - real stored values only.
        $run = $selected
            ? GscFetchRun::where('client_id', $selected->id)->whereIn('status', ['completed', 'partial'])->latest('id')->first()
            : null;

        $lastRuns = GscFetchRun::whereIn('client_id', $ids)->latest('id')->get()->unique('client_id')->keyBy('client_id');

        // Opportunities from each client's most recent finished analysis (the current picture, not a history sum).
        $latestRunIds = AnalysisRun::query()->accessibleBy($user)->whereIn('status', ['completed', 'partial'])->selectRaw('max(id) id')->groupBy('client_id')->pluck('id');
        $opp = SeoOpportunity::whereIn('analysis_run_id', $latestRunIds)->selectRaw('type, priority, count(*) c')->groupBy('type', 'priority')->get();
        $topOf = fn (string $type) => SeoOpportunity::whereIn('analysis_run_id', $latestRunIds)->where('type', $type)
            ->with('client:id,name')->orderByDesc('priority_score')->orderBy('id')->limit(5)->get();
        $open = fn ($q) => $q->where('review_status', '!=', 'rejected');
        $tasks = SeoTask::query()->accessibleBy($user);
        $taskStates = [
            'pending' => $open(clone $tasks)->where('execution_status', 'not_started')->count(),
            'approved' => $open(clone $tasks)->where('execution_status', 'approved')->count(),
            'in_progress' => $open(clone $tasks)->where('execution_status', 'in_progress')->count(),
            'completed' => $open(clone $tasks)->where('execution_status', 'completed')->count(),
            'rejected' => (clone $tasks)->where('review_status', 'rejected')->count(),
        ];

        return view('dashboard', [
            'oppTypes' => collect(array_keys(config('seo.categories')))->mapWithKeys(fn ($t) => [$t => (int) $opp->where('type', $t)->sum('c')])->all(),
            'oppPriorities' => collect(['high', 'medium', 'low'])->mapWithKeys(fn ($p) => [$p => (int) $opp->where('priority', $p)->sum('c')])->all(),
            'taskStates' => $taskStates,
            'topRanking' => $topOf('ranking_opportunity'),
            'topDeclines' => $topOf('page_decline'),
            'recentRuns' => AnalysisRun::query()->accessibleBy($user)->with('client:id,name')->latest('id')->limit(5)->get(),
            'recentTasks' => SeoTask::query()->accessibleBy($user)->with('client:id,name')->latest('id')->limit(5)->get(),
            'clients' => $clients,
            'selected' => $selected,
            'run' => $run,
            'totals' => $run ? $reader->totals($run) : null,
            'daily' => $run ? $reader->daily($run) : null,
            'lastRuns' => $lastRuns,
            'stats' => [
                'total' => $clients->count(),
                'active' => $clients->where('status', Client::STATUS_ACTIVE)->count(),
                'connected' => $clients->filter(fn ($c) => $c->gscConnection?->status === GscConnection::STATUS_CONNECTED)->count(),
                'latest_fetch' => $clients->max('last_data_fetch_at'),
            ],
            'activity' => ActivityLog::with(['user', 'client'])
                ->where(fn ($q) => $q->whereIn('client_id', $ids)->orWhere(fn ($w) => $w->whereNull('client_id')->where('user_id', $user->id)))
                ->latest('id')->limit(8)->get(),
        ]);
    }
}
