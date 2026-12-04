<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\SeoOpportunity;
use App\Services\Analysis\AnalysisPipeline;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Step 17: the SEO Opportunities page. Read-only evidence plus one explicit action: draft a task. */
class OpportunityController extends Controller
{
    private const SORTS = ['priority_score' => 'priority_score', 'entity' => 'entity', 'type' => 'type', 'status' => 'status', 'detected' => 'created_at', 'clicks' => 'clicks_change'];

    /** LIKE pattern with wildcards in user input escaped. */
    public static function like(string $v): string
    {
        return '%'.addcslashes($v, '%_'.chr(92)).'%';
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $clients = Client::accessibleBy($user)->orderBy('name')->get(['id', 'name']);
        $f = $request->validate([
            'client' => ['nullable', 'integer'], 'type' => ['nullable', 'in:'.implode(',', array_keys(config('seo.categories')))],
            'priority' => ['nullable', 'in:high,medium,low'], 'status' => ['nullable', 'in:detected,selected,task_created,covered,skipped'],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'search' => ['nullable', 'string', 'max:200'],
            'sort' => ['nullable', 'string'], 'dir' => ['nullable', 'in:asc,desc'], 'run' => ['nullable', 'integer'],
        ]);

        $scope = SeoOpportunity::query()->accessibleBy($user)
            ->when($f['client'] ?? null, fn ($q, $v) => $q->where('seo_opportunities.client_id', $v))
            ->when($f['run'] ?? null, fn ($q, $v) => $q->where('analysis_run_id', $v))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->whereDate('current_end', '>=', $v))
            ->when($f['to'] ?? null, fn ($q, $v) => $q->whereDate('current_end', '<=', $v))
            ->when($f['search'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->where('entity', 'like', self::like($v))->orWhere('related_page', 'like', self::like($v))));

        $counts = (clone $scope)->selectRaw('type, priority, count(*) c')->groupBy('type', 'priority')->get();
        $summary = [
            'total' => (int) $counts->sum('c'),
            'types' => collect(array_keys(config('seo.categories')))->mapWithKeys(fn ($t) => [$t => (int) $counts->where('type', $t)->sum('c')])->all(),
            'priorities' => collect(['high', 'medium', 'low'])->mapWithKeys(fn ($p) => [$p => (int) $counts->where('priority', $p)->sum('c')])->all(),
        ];

        $sort = $f['sort'] ?? 'priority_score';
        $sort = array_key_exists($sort, self::SORTS) ? $sort : 'priority_score';
        $dir = ($f['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

        $q = (clone $scope)->with(['client:id,name'])
            ->when($f['type'] ?? null, fn ($q, $v) => $q->where('type', $v))
            ->when($f['priority'] ?? null, fn ($q, $v) => $q->where('priority', $v))
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v));
        if ($sort === 'clicks') {
            $q->orderByRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(changes, '$.clicks_abs')) AS DECIMAL(14,2)) {$dir}");
        } else {
            $q->orderBy(self::SORTS[$sort], $dir);
        }
        $q->orderBy('seo_opportunities.id');

        return view('opportunities.index', [
            'rows' => $q->paginate(25)->withQueryString(), 'summary' => $summary, 'clients' => $clients,
            'filters' => $f, 'sort' => $sort, 'dir' => $dir, 'categories' => config('seo.categories'),
        ]);
    }

    public function show(Request $request, SeoOpportunity $opportunity)
    {
        $this->authorize('view', $opportunity->client);
        $opportunity->load(['client', 'analysisRun']);
        $task = $opportunity->covered_by_task_id
            ? \App\Models\SeoTask::find($opportunity->covered_by_task_id)
            : \App\Models\SeoTask::where('seo_opportunity_id', $opportunity->id)->first();

        return view('opportunities.show', [
            'o' => $opportunity, 'task' => $task,
            'relatedTasks' => \App\Models\SeoTask::where('client_id', $opportunity->client_id)->where('canonical_key', $opportunity->dedupe_key)->where('id', '!=', $task?->id ?? 0)->latest('id')->limit(5)->get(),
            'canGenerate' => in_array($opportunity->status, ['detected', 'skipped'], true) || ($opportunity->status === 'selected' && $opportunity->generation_status === 'failed'),
        ]);
    }

    public function generate(Request $request, SeoOpportunity $opportunity, AnalysisPipeline $pipeline): RedirectResponse
    {
        $this->authorize('fetchData', $opportunity->client); // same permission as running an analysis for this client
        @set_time_limit(180);
        $r = $pipeline->generateManually($opportunity, $request->user());

        return redirect()->route('opportunities.show', $opportunity)->with($r['ok'] ? 'status' : 'error', $r['message']);
    }
}
