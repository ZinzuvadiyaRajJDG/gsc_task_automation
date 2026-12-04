<?php

namespace App\Services\Tasks;

use App\Models\SeoOpportunity;
use App\Models\SeoTask;
use App\Models\TaskActivityLog;
use App\Models\TaskReview;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Human review and execution workflow for tasks (Step 25). Every transition is validated server-side against the
 * current database state inside a transaction with a row lock, so double clicks, stale pages and concurrent users
 * cannot skip a state. The AI can never call this: a User is always required.
 *
 *   pending --accept--> approved(accepted)        edited --approve--> approved
 *   pending|edited --reject--> rejected           pending|edited --edit--> edited (needs approve)
 *   approved --start--> in_progress --complete--> completed      rejected|completed --reopen (admin)--> pending/in_progress
 */
class TaskWorkflow
{
    public const EDITABLE_FIELDS = ['title', 'finding', 'explanation', 'proposed_actions', 'verification_method'];

    public function __construct(private ActivityLogger $log) {}

    /** @return array<string,string> action => label, for the actions valid in the task's CURRENT state. */
    public static function available(SeoTask $t, ?User $user = null): array
    {
        $a = match (true) {
            $t->review_status === 'rejected' => [],
            $t->execution_status === 'completed' => [],
            $t->execution_status === 'in_progress' => ['complete' => 'Mark completed'],
            $t->execution_status === 'approved' => ['start' => 'Start work', 'reject' => 'Reject'],
            $t->review_status === 'edited' => ['approve' => 'Approve edited task', 'request_edits' => 'Request changes', 'reject' => 'Reject'],
            default => ['accept' => 'Accept task', 'request_edits' => 'Request changes', 'reject' => 'Reject'],
        };
        if ($user?->isAdmin() && in_array($t->review_status === 'rejected' ? 'rejected' : $t->execution_status, ['rejected', 'completed'], true)) {
            $a['reopen'] = 'Reopen';
        }

        return $a;
    }

    public static function isEditable(SeoTask $t): bool
    {
        return in_array($t->review_status, ['pending', 'edited'], true) && $t->execution_status === 'not_started';
    }

    /** @throws InvalidArgumentException when the action is not valid in the task's current state */
    public function transition(SeoTask $task, string $action, User $by, ?string $comment = null): SeoTask
    {
        return DB::transaction(function () use ($task, $action, $by, $comment) {
            $t = SeoTask::whereKey($task->id)->lockForUpdate()->firstOrFail();
            $allowed = self::available($t, $by);
            if (! isset($allowed[$action])) {
                throw new InvalidArgumentException('That action is no longer available: the task is now "'.\App\Support\Format::taskState($t->review_status, $t->execution_status)[1].'". Reload the page.');
            }
            if (in_array($action, ['reject', 'request_edits'], true) && trim((string) $comment) === '') {
                throw new InvalidArgumentException($action === 'reject' ? 'Please give a reason for rejecting this task.' : 'Please describe what should change.');
            }

            $event = $action;
            $desc = null;
            switch ($action) {
                case 'accept':
                case 'approve':
                    $t->fill(['review_status' => $action === 'accept' ? 'accepted' : $t->review_status, 'execution_status' => 'approved', 'approved_by' => $by->id, 'approved_at' => now(), 'edit_request' => null]);
                    $this->review($t, $action === 'accept' ? 'accepted' : 'edited', $by, $comment, approve: true);
                    $desc = $action === 'accept' ? 'Task accepted and approved for execution.' : 'Edited task approved for execution.';
                    break;
                case 'reject':
                    $t->fill(['review_status' => 'rejected', 'open_key' => null]);
                    $this->review($t, 'rejected', $by, $comment);
                    $desc = 'Task rejected: '.$comment;
                    break;
                case 'request_edits':
                    $t->fill(['edit_request' => $comment]);
                    $this->review($t, 'pending', $by, $comment);
                    $desc = 'Changes requested: '.$comment;
                    break;
                case 'start':
                    $t->fill(['execution_status' => 'in_progress', 'started_at' => now()]);
                    $desc = 'Work started.';
                    break;
                case 'complete':
                    $t->fill(['execution_status' => 'completed', 'completed_at' => now(), 'open_key' => null]);
                    $desc = 'Task marked completed.'.($comment ? ' '.$comment : '');
                    break;
                case 'reopen':
                    $wasRejected = $t->review_status === 'rejected';
                    $key = $t->canonical_key;
                    if (SeoTask::where('open_key', $key)->where('id', '!=', $t->id)->exists()) {
                        throw new InvalidArgumentException('Another open task already covers this issue, so this one cannot be reopened.');
                    }
                    $t->fill($wasRejected
                        ? ['review_status' => 'pending', 'execution_status' => 'not_started', 'open_key' => $key, 'approved_by' => null, 'approved_at' => null]
                        : ['execution_status' => 'in_progress', 'completed_at' => null, 'open_key' => $key]);
                    $desc = 'Task reopened by an administrator.'.($comment ? ' '.$comment : '');
                    break;
            }

            try {
                $t->save();
            } catch (QueryException $e) { // unique open_key: someone else opened an equivalent task meanwhile
                throw new InvalidArgumentException('Another open task already covers this issue.');
            }
            $this->activity($t, $by, $event, $desc);
            $this->syncOpportunity($t);
            $this->log->log('task.'.$event, 'success', "{$t->task_uid}: {$event}", [], $t->client_id, $t, $by->id);

            return $t;
        });
    }

    /**
     * Save human edits. The original AI content is never modified; the before/after pair is recorded.
     * An edited task must still be approved explicitly.
     *
     * @param  array{title:string,finding:string,explanation:string,proposed_actions:string[],verification_method:string}  $data
     */
    public function edit(SeoTask $task, array $data, User $by, ?string $comment = null): SeoTask
    {
        return DB::transaction(function () use ($task, $data, $by, $comment) {
            $t = SeoTask::whereKey($task->id)->lockForUpdate()->firstOrFail();
            if (! self::isEditable($t)) {
                throw new InvalidArgumentException('This task can no longer be edited.');
            }
            $before = $this->content($t);
            $after = array_intersect_key($data, array_flip(self::EDITABLE_FIELDS));
            if ($before == $after) {
                throw new InvalidArgumentException('Nothing was changed.');
            }
            $t->fill($after + ['review_status' => 'edited', 'edit_request' => null])->save();
            TaskReview::create(['seo_task_id' => $t->id, 'reviewer_id' => $by->id, 'decision' => 'edited', 'comments' => $comment, 'original_content' => $before, 'modified_content' => $after, 'decided_at' => now()]);
            $this->activity($t, $by, 'edited', 'Task edited by a reviewer; explicit approval is still required.', ['changed' => array_keys(array_filter($after, fn ($v, $k) => $before[$k] != $v, ARRAY_FILTER_USE_BOTH))]);
            $this->log->log('task.edited', 'success', "{$t->task_uid}: edited", [], $t->client_id, $t, $by->id);

            return $t;
        });
    }

    public function assign(SeoTask $task, ?User $assignee, User $by): SeoTask
    {
        $task->update(['assigned_to' => $assignee?->id]);
        $this->activity($task, $by, 'assigned', $assignee ? 'Assigned to '.$assignee->name.'.' : 'Assignment removed.');

        return $task;
    }

    /** Current reviewable content (what the human sees and edits). */
    public function content(SeoTask $t): array
    {
        return ['title' => $t->title, 'finding' => $t->finding, 'explanation' => $t->explanation, 'proposed_actions' => array_values($t->proposed_actions ?? []), 'verification_method' => $t->verification_method];
    }

    private function review(SeoTask $t, string $decision, User $by, ?string $comment, bool $approve = false): void
    {
        TaskReview::create(['seo_task_id' => $t->id, 'reviewer_id' => $by->id, 'decision' => $decision, 'comments' => $comment, 'original_content' => $t->original_ai_content, 'modified_content' => $decision === 'edited' || $approve ? $this->content($t) : null, 'decided_at' => now()]);
    }

    private function activity(SeoTask $t, User $by, string $event, ?string $desc, array $meta = []): void
    {
        TaskActivityLog::create(['seo_task_id' => $t->id, 'user_id' => $by->id, 'event' => $event, 'description' => $desc, 'meta' => $meta ?: null]);
    }

    /** Keep the originating opportunity's status truthful when its task is closed. */
    private function syncOpportunity(SeoTask $t): void
    {
        if ($t->review_status === 'rejected' && $t->seo_opportunity_id) {
            SeoOpportunity::whereKey($t->seo_opportunity_id)->where('status', 'task_created')->update(['skip_reason' => 'Task '.$t->task_uid.' was rejected by a reviewer.']);
        }
    }
}
