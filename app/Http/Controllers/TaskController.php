<?php

namespace App\Http\Controllers;

use App\Models\AnalysisRun;
use App\Models\Client;
use App\Models\SeoOpportunity;
use App\Models\SeoTask;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Tasks\TaskWorkflow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/** Steps 23-25: task list, task detail and the human review/approval workflow. */
class TaskController extends Controller
{
    public const STATES = ['pending' => 'Pending review', 'approved' => 'Approved', 'in_progress' => 'In progress', 'completed' => 'Completed', 'rejected' => 'Rejected'];

    private const SORTS = ['generated' => 'generated_at', 'task' => 'task_uid', 'title' => 'title', 'priority' => 'priority', 'state' => 'execution_status', 'type' => 'type'];

    public function __construct(private TaskWorkflow $workflow) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $f = $request->validate([
            'client' => ['nullable', 'integer'], 'state' => ['nullable', Rule::in(array_keys(self::STATES))], 'priority' => ['nullable', 'in:high,medium,low'],
            'type' => ['nullable', 'in:'.implode(',', array_keys(config('seo.categories')))], 'assignee' => ['nullable', 'string', 'max:12'],
            'search' => ['nullable', 'string', 'max:200'], 'sort' => ['nullable', 'string'], 'dir' => ['nullable', 'in:asc,desc'],
        ]);

        $scope = SeoTask::query()->accessibleBy($user)
            ->when($f['client'] ?? null, fn ($q, $v) => $q->where('seo_tasks.client_id', $v))
            ->when($f['priority'] ?? null, fn ($q, $v) => $q->where('priority', $v))
            ->when($f['type'] ?? null, fn ($q, $v) => $q->where('type', $v))
            ->when($f['assignee'] ?? null, fn ($q, $v) => $v === 'none' ? $q->whereNull('assigned_to') : ($v === 'me' ? $q->where('assigned_to', $user->id) : $q->where('assigned_to', (int) $v)))
            ->when($f['search'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->where('title', 'like', OpportunityController::like($v))->orWhere('url', 'like', OpportunityController::like($v))->orWhere('query', 'like', OpportunityController::like($v))->orWhere('task_uid', 'like', OpportunityController::like($v))));

        $summary = ['total' => (clone $scope)->count()];
        foreach (array_keys(self::STATES) as $s) {
            $summary[$s] = $this->state(clone $scope, $s)->count();
        }

        $sort = array_key_exists($f['sort'] ?? '', self::SORTS) ? $f['sort'] : 'generated';
        $dir = ($f['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
        $q = $this->state(clone $scope, $f['state'] ?? null)->with(['client:id,name', 'assignee:id,name']);
        $sort === 'priority'
            ? $q->orderByRaw("FIELD(priority, 'high', 'medium', 'low') ".($dir === 'asc' ? 'asc' : 'desc'))
            : $q->orderBy(self::SORTS[$sort], $dir);
        $q->orderByDesc('seo_tasks.id');

        return view('tasks.index', [
            'rows' => $q->paginate(20)->withQueryString(), 'summary' => $summary, 'filters' => $f, 'sort' => $sort, 'dir' => $dir,
            'clients' => Client::accessibleBy($user)->orderBy('name')->get(['id', 'name']), 'states' => self::STATES, 'categories' => config('seo.categories'),
            'assignees' => User::where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function show(Request $request, SeoTask $task)
    {
        $this->authorize('view', $task);
        $task->load(['client', 'opportunity', 'assignee', 'reviews.reviewer:id,name', 'activity.user:id,name']);
        $run = $task->analysis_run_id ? AnalysisRun::find($task->analysis_run_id) : null;

        return view('tasks.show', [
            't' => $task, 'run' => $run, 'actions' => TaskWorkflow::available($task, $request->user()), 'editable' => TaskWorkflow::isEditable($task),
            'assignable' => User::where('is_active', true)->where(fn ($q) => $q->where('role', 'admin')->orWhereHas('clients', fn ($c) => $c->whereKey($task->client_id)))->orderBy('name')->get(['id', 'name']),
            'protectedLink' => route('tasks.show', $task),
        ]);
    }

    public function update(Request $request, SeoTask $task): RedirectResponse
    {
        $this->authorize('review', $task);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'], 'finding' => ['required', 'string', 'max:3000'], 'explanation' => ['required', 'string', 'max:3000'],
            'proposed_actions' => ['required', 'string', 'max:6000'], 'verification_method' => ['required', 'string', 'max:2000'], 'comment' => ['nullable', 'string', 'max:1000'],
        ]);
        $actions = collect(preg_split('/\R/', $data['proposed_actions']))->map(fn ($l) => trim((string) preg_replace('/^[-*•\d.)\s]+/u', '', $l)))->filter()->values();
        if ($actions->isEmpty() || $actions->count() > 8 || $actions->contains(fn ($a) => mb_strlen($a) > 500)) {
            return back()->withInput()->withErrors(['proposed_actions' => 'Enter between 1 and 8 actions, one per line, each at most 500 characters.']);
        }
        $content = ['title' => trim($data['title']), 'finding' => trim($data['finding']), 'explanation' => trim($data['explanation']), 'proposed_actions' => $actions->all(), 'verification_method' => trim($data['verification_method'])];

        try {
            $this->workflow->edit($task, $content, $request->user(), $data['comment'] ?? null);
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('tasks.show', $task)->with('status', 'Changes saved. The original AI draft is preserved; the edited task must still be approved.');
    }

    public function transition(Request $request, SeoTask $task): RedirectResponse
    {
        $data = $request->validate(['action' => ['required', 'in:accept,approve,reject,request_edits,start,complete,reopen'], 'comment' => ['nullable', 'string', 'max:1000']]);
        $this->authorize($data['action'] === 'reopen' ? 'reopen' : 'review', $task);

        try {
            $this->workflow->transition($task, $data['action'], $request->user(), $data['comment'] ?? null);
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('tasks.show', $task)->with('status', 'Task updated.');
    }

    public function assign(Request $request, SeoTask $task): RedirectResponse
    {
        $this->authorize('assign', $task);
        $data = $request->validate(['assigned_to' => ['nullable', 'integer']]);
        $assignee = null;
        if ($data['assigned_to'] ?? null) {
            $assignee = User::where('is_active', true)->whereKey($data['assigned_to'])->first();
            if (! $assignee || ! $assignee->canAccessClient($task->client_id)) {
                return back()->with('error', 'That person cannot be assigned: they do not have access to this client.');
            }
        }
        $this->workflow->assign($task, $assignee, $request->user());

        return redirect()->route('tasks.show', $task)->with('status', $assignee ? 'Assigned to '.$assignee->name.'.' : 'Assignment removed.');
    }

    /**
     * Administrator-only: permanently delete a task (its reviews and activity cascade). The findings it came from are
     * returned to "detected" so a fresh task can be generated for them later.
     */
    public function destroy(Request $request, SeoTask $task, ActivityLogger $log): RedirectResponse
    {
        $this->authorize('delete', $task);
        $uid = $task->task_uid;

        DB::transaction(function () use ($task, $uid) {
            SeoOpportunity::where(fn ($q) => $q->whereKey($task->seo_opportunity_id)->orWhere('covered_by_task_id', $task->id))
                ->whereIn('status', ['task_created', 'covered'])
                ->update([
                    'status' => 'detected', 'generation_status' => null, 'covered_by_task_id' => null,
                    'skip_reason' => "Its task {$uid} was deleted by an administrator; a new task can be generated.",
                ]);
            $task->delete();
        });

        $log->log('task.deleted', 'success', "Task {$uid} deleted", ['task_uid' => $uid, 'type' => $task->type, 'title' => $task->title], $task->client_id, null, $request->user()->id);

        return redirect()->route('tasks.index')->with('status', "Task {$uid} deleted.");
    }

    /** Filter by the combined state shown to people. */
    private function state(Builder $q, ?string $state): Builder
    {
        return match ($state) {
            'pending' => $q->where('review_status', '!=', 'rejected')->where('execution_status', 'not_started'),
            'approved' => $q->where('review_status', '!=', 'rejected')->where('execution_status', 'approved'),
            'in_progress' => $q->where('review_status', '!=', 'rejected')->where('execution_status', 'in_progress'),
            'completed' => $q->where('review_status', '!=', 'rejected')->where('execution_status', 'completed'),
            'rejected' => $q->where('review_status', 'rejected'),
            default => $q,
        };
    }
}
