<?php

namespace App\Services\Tasks;

use App\Models\SeoOpportunity;
use App\Models\SeoTask;
use App\Models\TaskActivityLog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates a Pending-Review task from a qualified opportunity + validated Gemini content.
 * Duplicate prevention is enforced by the database (unique open_key / idempotency_key) inside a transaction,
 * so concurrent requests, retries and repeated runs cannot create two open tasks for the same issue.
 */
class TaskFactory
{
    /** Task states that keep the issue "open" (the open_key stays reserved). */
    public const OPEN_REVIEW = ['pending', 'accepted', 'edited'];

    /** @return array{task:SeoTask,created:bool} created=false when an existing open task already covers the issue */
    public function createFromOpportunity(SeoOpportunity $o, array $content, array $gaps = [], ?int $aiLogId = null): array
    {
        $existing = $this->openTaskFor($o);
        if ($existing) {
            return ['task' => $existing, 'created' => false];
        }

        try {
            $task = DB::transaction(function () use ($o, $content, $gaps, $aiLogId) {
                if (SeoTask::where('analysis_run_id', $o->analysis_run_id)->count() >= config('analysis.hard_task_cap')) {
                    throw new \RuntimeException('Task cap for this cycle reached.');
                }
                $task = SeoTask::create([
                    'task_uid' => 'TMP-'.Str::random(14),
                    'client_id' => $o->client_id,
                    'analysis_run_id' => $o->analysis_run_id,
                    'seo_opportunity_id' => $o->id,
                    'title' => $content['task_title'],
                    'type' => $o->type,
                    'priority' => $o->priority,
                    'url' => $o->entity_type === 'page' ? $o->entity : $o->related_page,
                    'query' => $o->entity_type === 'query' ? $o->entity : null,
                    'current_start' => $o->current_start, 'current_end' => $o->current_end,
                    'previous_start' => $o->previous_start, 'previous_end' => $o->previous_end,
                    'metrics' => [
                        'current' => $o->current_metrics, 'previous' => $o->previous_metrics, 'changes' => $o->changes,
                        'source' => $o->evidence['source'] ?? null, 'entity_type' => $o->entity_type,
                        'confirmed_pages' => $o->evidence['confirmed_pages'] ?? [],
                        'detection_reason' => $o->detection_reason, 'priority_score' => $o->priority_score, 'priority_reason' => $o->priority_reason,
                    ],
                    'finding' => $content['finding'],
                    'explanation' => $content['opportunity_explanation'],
                    'proposed_actions' => $content['proposed_actions'],
                    'verification_method' => $content['verification_method'],
                    'data_gaps' => trim(implode("\n", array_filter([...$gaps, $content['data_gap_notes'] ?? '']))) ?: null,
                    'original_ai_content' => $content + ['ai_request_log_id' => $aiLogId],
                    'review_status' => 'pending',
                    'execution_status' => 'not_started',
                    'canonical_key' => $o->dedupe_key,
                    'open_key' => $o->dedupe_key,
                    'idempotency_key' => sha1('task|opportunity|'.$o->id),
                    'generated_at' => now(),
                ]);
                $task->update(['task_uid' => 'TSK-'.str_pad((string) $task->id, 5, '0', STR_PAD_LEFT)]);
                TaskActivityLog::create(['seo_task_id' => $task->id, 'user_id' => null, 'event' => 'created', 'description' => $aiLogId ? 'Task drafted by AI from verified Search Console evidence; awaiting human review.' : 'Task created from verified Search Console evidence (no AI request recorded); awaiting human review.', 'meta' => ['analysis_run_id' => $o->analysis_run_id, 'opportunity_id' => $o->id]]);

                return $task;
            });
        } catch (QueryException $e) {
            // Unique violation = another request/run created the same task first: treat as covered, never as an error.
            if ($existing = $this->openTaskFor($o) ?? SeoTask::where('idempotency_key', sha1('task|opportunity|'.$o->id))->first()) {
                return ['task' => $existing, 'created' => false];
            }
            throw $e;
        }

        return ['task' => $task, 'created' => true];
    }

    public function openTaskFor(SeoOpportunity $o): ?SeoTask
    {
        return SeoTask::where('open_key', $o->dedupe_key)->first();
    }

    /** Attach newly detected evidence to an existing open task instead of creating a second one. */
    public function attachEvidence(SeoTask $task, SeoOpportunity $o): void
    {
        TaskActivityLog::create([
            'seo_task_id' => $task->id, 'user_id' => null, 'event' => 'evidence_added',
            'description' => 'The same issue was detected again in a later analysis; no new task was created.',
            'meta' => ['analysis_run_id' => $o->analysis_run_id, 'opportunity_id' => $o->id, 'current_metrics' => $o->current_metrics, 'previous_metrics' => $o->previous_metrics, 'changes' => $o->changes,
                'current_start' => $o->current_start?->toDateString(), 'current_end' => $o->current_end?->toDateString()],
        ]);
    }
}
