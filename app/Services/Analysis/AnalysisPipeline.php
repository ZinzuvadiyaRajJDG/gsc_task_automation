<?php

namespace App\Services\Analysis;

use App\Exceptions\AnalysisBusyException;
use App\Exceptions\DataNotFinalException;
use App\Exceptions\GeminiException;
use App\Exceptions\GscException;
use App\Models\AnalysisRun;
use App\Models\Client;
use App\Models\GscFetchRun;
use App\Models\SeoOpportunity;
use App\Models\SeoTask;
use App\Models\TimeTracking;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Gemini\GeminiConfig;
use App\Services\Gemini\GeminiTaskGenerator;
use App\Services\Gsc\ComparisonPeriods;
use App\Services\Gsc\DateRangeValidator;
use App\Services\Gsc\GscCollector;
use App\Services\Gsc\PerformanceReader;
use App\Services\Gsc\UrlInspectionCollector;
use App\Services\Tasks\TaskFactory;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * The single analysis workflow shared by Run Now (browser), scheduled runs (Day 3 cron) and the CLI:
 *
 *   fetching -> validating -> comparing -> detecting -> generating -> completed | partial | failed
 *
 * Each advance() performs ONE bounded unit of work (generating handles one opportunity per call), is protected by an
 * atomic lock and a DB-persisted per-client active_key, and records real stage timings. Nothing here simulates progress.
 */
class AnalysisPipeline
{
    public function __construct(
        private GscCollector $collector,
        private PerformanceReader $reader,
        private RuleSet $rules,
        private OpportunityDetector $detector,
        private GeminiTaskGenerator $generator,
        private GeminiConfig $gemini,
        private TaskFactory $tasks,
        private DateRangeValidator $validator,
        private ActivityLogger $log,
        private UrlInspectionCollector $inspections,
    ) {}

    // ------------------------------------------------------------------ lifecycle

    /**
     * @param  array{use_stored?:bool,include_query_pages?:bool}  $options
     *
     * @throws InvalidArgumentException invalid dates / inactive client
     * @throws AnalysisBusyException another analysis is active for this client
     */
    public function start(Client $client, ComparisonPeriods $periods, string $searchType = 'web', ?User $user = null, string $trigger = 'manual', array $options = []): AnalysisRun
    {
        if ($errors = $this->validator->errors($periods)) {
            throw new InvalidArgumentException(implode(' ', $errors));
        }
        if (! in_array($searchType, config('gsc.search_types'), true)) {
            throw new InvalidArgumentException('Unsupported search type.');
        }
        if (! $client->isActive()) {
            throw new InvalidArgumentException('The client is inactive.');
        }

        $this->releaseStale($client);

        try {
            $run = AnalysisRun::create([
                'client_id' => $client->id, 'user_id' => $user?->id, 'trigger' => $trigger, 'search_type' => $searchType,
                'current_start' => $periods->currentStart, 'current_end' => $periods->currentEnd,
                'previous_start' => $periods->previousStart, 'previous_end' => $periods->previousEnd,
                'status' => 'queued', 'stage' => 'queued', 'active_key' => $this->activeKey($client),
                'rules_snapshot' => $this->rules->snapshot($client), 'options' => $options, 'heartbeat_at' => now(),
                'summary' => ['stages' => []],
            ]);
        } catch (QueryException $e) {
            $active = AnalysisRun::where('active_key', $this->activeKey($client))->first();
            if ($active) {
                throw new AnalysisBusyException($active);
            }
            throw $e;
        }

        $this->log->log('analysis.started', 'info', "Analysis #{$run->id} started ({$trigger})", ['periods' => $periods->toArray(), 'search_type' => $searchType], $client, $run, $user?->id);

        return $run;
    }

    /** Execute the next unit of work. Safe to call repeatedly and concurrently (a second caller simply returns the current state). */
    public function advance(AnalysisRun $run): AnalysisRun
    {
        $lock = Cache::lock('analysis-run-'.$run->id, 900);
        if (! $lock->get()) {
            return $run->fresh();
        }

        try {
            $run = $run->fresh();
            if ($this->isTerminal($run)) {
                return $run;
            }
            $run->update(['heartbeat_at' => now()]);

            try {
                match ($run->stage) {
                    'queued' => $this->begin($run),
                    'fetching' => $this->fetching($run),
                    'validating' => $this->validating($run),
                    'comparing' => $this->comparing($run),
                    'detecting' => $this->detecting($run),
                    'generating' => $this->generating($run),
                    default => throw new \LogicException("Unknown stage {$run->stage}"),
                };
            } catch (Throwable $e) {
                $this->fail($run->fresh(), $e);
            }
        } finally {
            $lock->release();
        }

        return $run->fresh();
    }

    /** Drive a run to a terminal state (CLI / scheduler / tests). Bounded by $maxSteps. */
    public function runToCompletion(AnalysisRun $run, int $maxSteps = 40): AnalysisRun
    {
        for ($i = 0; $i < $maxSteps && ! $this->isTerminal($run); $i++) {
            $run = $this->advance($run);
        }

        return $run->fresh();
    }

    /**
     * Safe stage retry: a failed run resumes at the stage that failed; a partial run re-attempts only the
     * opportunities whose generation failed or is still pending (never re-detecting, never exceeding the cap).
     *
     * @throws AnalysisBusyException
     */
    public function retry(AnalysisRun $run, ?User $by = null): AnalysisRun
    {
        $run = $run->fresh();
        if (! in_array($run->status, ['failed', 'partial'], true)) {
            throw new InvalidArgumentException('Only failed or partially completed analyses can be retried.');
        }
        if ($run->retry_count >= config('analysis.max_run_retries')) {
            throw new InvalidArgumentException('The retry limit for this analysis has been reached. Start a new analysis instead.');
        }

        $stage = $run->status === 'failed' ? ($run->summary['failed_stage'] ?? 'fetching') : 'generating';
        if ($run->status === 'partial') {
            SeoOpportunity::where('analysis_run_id', $run->id)->where('status', 'selected')->whereIn('generation_status', ['failed'])
                ->where('generation_attempts', '<', config('analysis.max_generation_attempts'))->update(['generation_status' => 'pending', 'generation_error' => null]);
            if (! SeoOpportunity::where('analysis_run_id', $run->id)->where('status', 'selected')->where('generation_status', 'pending')->exists()) {
                throw new InvalidArgumentException('Nothing is left to retry: every failed item has used its attempts.');
            }
        }

        try {
            $run->update(['status' => 'running', 'stage' => $stage, 'active_key' => $this->activeKey($run->client), 'retry_count' => $run->retry_count + 1, 'error_summary' => null, 'finished_at' => null, 'heartbeat_at' => now()]);
        } catch (QueryException $e) {
            throw new AnalysisBusyException(AnalysisRun::where('active_key', $this->activeKey($run->client))->firstOrFail());
        }
        $this->log->log('analysis.retry', 'info', "Analysis #{$run->id} retry from {$stage}", [], $run->client_id, $run, $by?->id);

        return $run->fresh();
    }

    public function isTerminal(AnalysisRun $run): bool
    {
        return in_array($run->status, ['completed', 'partial', 'failed'], true);
    }

    // ------------------------------------------------------------------ stages

    private function begin(AnalysisRun $run): void
    {
        $run->update(['status' => 'running', 'started_at' => $run->started_at ?? now(), 'stage' => 'fetching']);
    }

    private function fetching(AnalysisRun $run): void
    {
        $this->stage($run, 'fetching');
        $client = $run->client()->with('gscConnection')->first();
        $periods = $this->periods($run);

        if ($run->options['use_stored'] ?? false) {
            $fetch = $this->reader->latestRun($client, $periods, $run->search_type);
            if (! $fetch) {
                throw new \DomainException('No stored Search Console snapshot exists for these dates and search type. Run again without "use stored data" to fetch from Google.');
            }
            $status = 'reused';
        } else {
            $fetch = $this->collector->collect($client, $periods, $run->search_type, $run->user, $run->trigger, (bool) ($run->options['include_query_pages'] ?? false));
            $status = $fetch->status;
            if (! $fetch->hasUsableData()) {
                throw new GscException('Search Console collection failed: '.($fetch->error_message ?: 'no usable data was returned.'), (string) ($fetch->stats['failure_kind'] ?? 'transient'));
            }
            $fetch->update(['analysis_run_id' => $run->id]);
        }

        $run->update(['gsc_fetch_run_id' => $fetch->id, 'gsc_status' => $status, 'stage' => 'validating']);
        $this->stageDone($run, 'fetching', 'done', $status === 'reused' ? 'Stored snapshot #'.$fetch->id.' reused (no Google request).' : "Snapshot #{$fetch->id} collected ({$fetch->status}).");
    }

    private function validating(AnalysisRun $run): void
    {
        $this->stage($run, 'validating');
        $fetch = $run->gsc_fetch_run_id ? GscFetchRun::find($run->gsc_fetch_run_id) : null;
        if (! $fetch || ! $fetch->hasUsableData()) {
            throw new \DomainException('The source snapshot is missing or unusable.');
        }
        if (($run->options['require_final'] ?? false) && ! ($fetch->completeness['is_complete'] ?? true)) {
            // Scheduled runs never analyse provisional data: wait and re-fetch the same intended periods later.
            $first = $fetch->completeness['first_incomplete_date'] ?? null;
            throw new DataNotFinalException('Search Console has not finalised all dates in the selected periods yet (first incomplete date: '.($first ?? 'unknown').').', $first);
        }
        $totals = $this->reader->totals($fetch);
        if (! $totals['current'] || ! $totals['previous']) {
            if (collect($fetch->data_gaps ?? [])->contains(fn ($g) => ($g['type'] ?? '') === 'dataset_failed' && ($g['dataset'] ?? '') === 'total')) {
                throw new GscException('The property-level totals request failed, so the comparison cannot be trusted yet. It will be fetched again.', 'transient');
            }
            throw new \DomainException('Property-level totals are missing for one or both periods, so the comparison cannot be trusted. This is "no data returned", not zero.');
        }

        $gaps = [];
        foreach ($fetch->data_gaps ?? [] as $g) {
            $gaps[] = ['source' => 'gsc'] + $g;
        }
        if (! ($fetch->completeness['is_complete'] ?? true)) {
            $gaps[] = ['source' => 'gsc', 'type' => 'incomplete_period', 'message' => 'The source period includes dates Search Console has not finalised; findings are provisional.'];
        }
        if (! $fetch->pageRows()->exists() && ! $fetch->queryRows()->exists()) {
            $gaps[] = ['source' => 'gsc', 'type' => 'no_entity_rows', 'message' => 'No page or query rows were stored, so no opportunities can be detected.'];
        }

        $run->update(['data_gaps' => $gaps, 'stage' => 'comparing']);
        $this->stageDone($run, 'validating', 'done', count($gaps) ? count($gaps).' data gap(s) recorded.' : 'Source data complete.');
    }

    private function comparing(AnalysisRun $run): void
    {
        $this->stage($run, 'comparing');
        $totals = $this->reader->totals(GscFetchRun::findOrFail($run->gsc_fetch_run_id));
        $row = fn ($r) => ['clicks' => $r->clicks, 'impressions' => $r->impressions, 'position' => $r->position];
        $summary = $run->summary ?? [];
        $summary['totals'] = Comparison::compare($row($totals['current']), $row($totals['previous']));
        $run->update(['summary' => $summary, 'stage' => 'detecting']);
        $this->stageDone($run, 'comparing', 'done', 'Property totals compared.');
    }

    private function detecting(AnalysisRun $run): void
    {
        $this->stage($run, 'detecting');
        $fetch = GscFetchRun::findOrFail($run->gsc_fetch_run_id);
        $rules = $run->rules_snapshot['effective'];

        // Ask Google about the most visible pages first (indexing / structured data). Never fails the analysis.
        $inspection = ['checked' => 0, 'reused' => 0, 'failed' => 0, 'gaps' => []];
        if (array_intersect(['indexing_issue', 'markup_issue'], $rules['enabled_categories'])) {
            try {
                $inspection = $this->inspections->collect($fetch, $rules);
            } catch (Throwable $e) {
                $inspection['gaps'][] = ['type' => 'inspection_unavailable', 'message' => 'URL inspection was skipped: '.Str::limit($e->getMessage(), 200)];
            }
        }
        $res = $this->detector->detect($fetch, $rules);
        $res['gaps'] = array_merge($inspection['gaps'], $res['gaps']);
        $limit = min((int) $rules['task_limit'], (int) config('analysis.hard_task_cap'), (int) ($run->options['task_cap'] ?? 99));

        $dupes = 0;
        $selected = 0;
        DB::transaction(function () use ($run, $res, $limit, &$dupes, &$selected) {
            SeoOpportunity::where('analysis_run_id', $run->id)->delete(); // idempotent when this stage is retried
            $selectedPages = [];

            foreach ($res['opportunities'] as $o) {
                $row = SeoOpportunity::create([
                    'client_id' => $run->client_id, 'analysis_run_id' => $run->id, 'type' => $o['type'], 'entity_type' => $o['entity_type'], 'entity' => $o['entity'], 'entity_hash' => $o['entity_hash'],
                    'related_page' => $o['related_page'], 'current_metrics' => $o['current_metrics'], 'previous_metrics' => $o['previous_metrics'], 'changes' => $o['changes'],
                    'priority' => $o['priority'], 'priority_score' => $o['priority_score'], 'priority_reason' => $o['priority_reason'], 'detection_reason' => $o['detection_reason'],
                    'evidence' => $o['evidence'] + ['priority_components' => $o['components'], 'rank' => $o['rank']], 'rank' => $o['rank'], 'status' => 'detected', 'dedupe_key' => $o['dedupe_key'],
                    'current_start' => $run->current_start, 'current_end' => $run->current_end, 'previous_start' => $run->previous_start, 'previous_end' => $run->previous_end,
                ]);

                if ($existing = $this->tasks->openTaskFor($row)) {
                    $row->update(['status' => 'covered', 'generation_status' => 'covered', 'covered_by_task_id' => $existing->id, 'skip_reason' => "An open task ({$existing->task_uid}) already covers this issue; evidence was attached to it."]);
                    $this->tasks->attachEvidence($existing, $row);
                    $dupes++;

                    continue;
                }
                if ($selected >= $limit) {
                    $row->update(['status' => 'skipped', 'skip_reason' => "Not selected: the limit of {$limit} task(s) per cycle was reached (ranked #{$o['rank']})."]);

                    continue;
                }
                if ($o['entity_type'] === 'query' && $o['related_page'] && isset($selectedPages[$o['type'].'|'.RuleSet::normaliseUrl($o['related_page'])])) {
                    $row->update(['status' => 'skipped', 'skip_reason' => 'Overlaps a selected finding of the same category on its confirmed landing page; kept as supporting evidence.']);

                    continue;
                }
                $row->update(['status' => 'selected', 'generation_status' => 'pending']);
                $selected++;
                if ($o['entity_type'] === 'page') {
                    $selectedPages[$o['type'].'|'.RuleSet::normaliseUrl($o['entity'])] = true;
                }
            }
        });

        $gaps = array_merge($run->data_gaps ?? [], array_map(fn ($g) => ['source' => 'analysis'] + $g, $res['gaps']));
        $summary = $run->summary ?? [];
        $summary['detection'] = $res['stats'] + ['selected' => $selected, 'task_limit' => $limit] + ['inspection' => array_diff_key($inspection, ['gaps' => 1])];
        $run->update([
            'data_gaps' => $gaps, 'summary' => $summary, 'opportunities_count' => count($res['opportunities']), 'duplicates_skipped' => $dupes, 'stage' => 'generating',
        ]);
        $this->log->log('analysis.detected', 'info', "Analysis #{$run->id}: ".count($res['opportunities'])." opportunities detected, {$selected} selected", ['selected' => $selected, 'duplicates' => $dupes], $run->client_id, $run);
        $this->stageDone($run, 'detecting', 'done', count($res['opportunities'])." opportunit(y/ies) detected, {$selected} selected for task generation, {$dupes} already covered.");
    }

    private function generating(AnalysisRun $run): void
    {
        $this->stage($run, 'generating');
        $pending = SeoOpportunity::where('analysis_run_id', $run->id)->where('status', 'selected')->where('generation_status', 'pending')->orderBy('rank')->get();

        if ($pending->isEmpty()) {
            $this->finish($run);

            return;
        }
        if ($reason = $this->gemini->notReadyReason()) {
            // Evidence and opportunities stay; generation is pending, not faked.
            $run->update(['ai_status' => 'not_ready']);
            $this->stageDone($run, 'generating', 'blocked', $reason);
            $this->finish($run, $reason);

            return;
        }

        $fatal = $this->generateOne($run, $pending->first());
        if ($fatal) {
            // Every remaining call would fail the same way: stop cleanly, keep them pending for a later retry.
            $run->update(['ai_status' => 'failed']);
            $this->stageDone($run, 'generating', 'failed', $fatal->getMessage());
            $this->finish($run, $fatal->getMessage());

            return;
        }

        $run->update(['heartbeat_at' => now()]);
        if (! SeoOpportunity::where('analysis_run_id', $run->id)->where('status', 'selected')->where('generation_status', 'pending')->exists()) {
            $this->finish($run);
        }
    }

    /**
     * One Gemini generation attempt for one selected opportunity.
     *
     * @return GeminiException|null a failure that makes further calls pointless (auth, model, quota, budget, not ready)
     */
    private function generateOne(AnalysisRun $run, SeoOpportunity $o): ?GeminiException
    {
        $o->increment('generation_attempts');
        $gaps = collect($run->data_gaps ?? [])->pluck('message')->filter()->take(6)->values()->all();

        try {
            $r = $this->generator->generate($o, $gaps, ['analysis_run_id' => $run->id]);
            $this->log->log('gemini.generated', 'success', "Gemini draft received for opportunity #{$o->id}", ['ai_request_id' => $r['log']->id], $run->client_id, $o);
            $made = $this->tasks->createFromOpportunity($o, $r['content'], $gaps, $r['log']->id);
            if ($made['created']) {
                $this->log->log('task.created', 'success', "{$made['task']->task_uid} created from opportunity #{$o->id} (awaiting review)", ['opportunity_id' => $o->id, 'ai_request_id' => $r['log']->id], $run->client_id, $made['task']);
                $o->update(['status' => 'task_created', 'generation_status' => 'generated', 'generation_error' => null, 'generation_error_kind' => null]);
            } else {
                $o->update(['status' => 'covered', 'generation_status' => 'covered', 'covered_by_task_id' => $made['task']->id, 'skip_reason' => "An open task ({$made['task']->task_uid}) already covers this issue."]);
                $this->tasks->attachEvidence($made['task'], $o);
            }
        } catch (GeminiException $e) {
            $o->update(['generation_status' => 'failed', 'generation_error' => Str::limit($e->getMessage(), 400), 'generation_error_kind' => $e->kind]);
            $this->log->log('gemini.failed', 'failure', "Gemini generation failed for opportunity #{$o->id} ({$e->kind})", ['kind' => $e->kind, 'error' => Str::limit($e->getMessage(), 300)], $run->client_id, $o);

            return in_array($e->kind, ['not_ready', 'auth', 'model', 'limit', 'quota'], true) ? $e : null;
        }

        return null;
    }

    /**
     * Manual generation for one finding from the Opportunities page: same generator, same duplicate checks, same cap.
     *
     * @return array{ok:bool,message:string}
     */
    public function generateManually(SeoOpportunity $o, ?User $by = null): array
    {
        $run = $o->analysisRun;
        if (! in_array($o->status, ['detected', 'skipped'], true) && ! ($o->status === 'selected' && $o->generation_status === 'failed')) {
            return ['ok' => false, 'message' => 'This finding is not eligible for task generation (it already has a task or is being processed).'];
        }
        if (! $this->isTerminal($run)) {
            return ['ok' => false, 'message' => 'The analysis for this finding is still running. Wait for it to finish.'];
        }
        if ($existing = $this->tasks->openTaskFor($o)) {
            $o->update(['status' => 'covered', 'generation_status' => 'covered', 'covered_by_task_id' => $existing->id, 'skip_reason' => "An open task ({$existing->task_uid}) already covers this issue."]);
            $this->tasks->attachEvidence($existing, $o);

            return ['ok' => false, 'message' => "An open task ({$existing->task_uid}) already covers this issue; the evidence was attached to it."];
        }
        $reselect = $o->status === 'selected'; // a failed item already holds one of the cycle's slots
        if (! $reselect && $this->slotsLeft($run) <= 0) {
            return ['ok' => false, 'message' => 'The task limit for this analysis cycle has been reached.'];
        }
        if ($o->generation_attempts >= config('analysis.max_generation_attempts')) {
            return ['ok' => false, 'message' => 'The generation attempt limit for this finding has been reached.'];
        }
        if ($reason = $this->gemini->notReadyReason()) {
            return ['ok' => false, 'message' => $reason];
        }

        $lock = Cache::lock('analysis-run-'.$run->id, 300);
        if (! $lock->get()) {
            return ['ok' => false, 'message' => 'Another action is already working on this analysis. Try again in a moment.'];
        }
        try {
            $o->update(['status' => 'selected', 'generation_status' => 'pending', 'skip_reason' => null, 'generation_error' => null]);
            $this->generateOne($run, $o);
            $this->refreshOutcome($run->fresh());
        } finally {
            $lock->release();
        }

        $o = $o->fresh();
        $this->log->log('opportunity.generate', $o->generation_status === 'generated' ? 'success' : 'failure', "Manual task generation for opportunity #{$o->id}: {$o->generation_status}", [], $o->client_id, $o, $by?->id);

        return $o->generation_status === 'generated'
            ? ['ok' => true, 'message' => 'Task drafted and queued for review.']
            : ['ok' => false, 'message' => $o->generation_error ?: 'The task could not be generated.'];
    }

    // ------------------------------------------------------------------ completion / failure

    /** @return array{status:string,ai:string,selected:int,generated:int,failed:int,pending:int,covered:int} */
    private function outcome(AnalysisRun $run): array
    {
        $opps = SeoOpportunity::where('analysis_run_id', $run->id);
        $selected = (clone $opps)->whereIn('status', ['selected', 'task_created'])->count();
        $generated = (clone $opps)->where('status', 'task_created')->count();
        $failed = (clone $opps)->where('status', 'selected')->where('generation_status', 'failed')->count();
        $pending = (clone $opps)->where('status', 'selected')->where('generation_status', 'pending')->count();
        $covered = (clone $opps)->where('status', 'covered')->count();

        $ai = match (true) {
            $selected === 0 => 'not_required',
            $failed + $pending === 0 => 'completed',
            $generated > 0 => 'partial',
            default => $run->ai_status === 'not_ready' ? 'not_ready' : 'failed',
        };

        return [
            'status' => ($failed + $pending === 0) ? 'completed' : 'partial', 'ai' => $ai,
            'selected' => $selected, 'generated' => $generated, 'failed' => $failed, 'pending' => $pending, 'covered' => $covered,
        ];
    }

    /** Recalculate counters/status after generation happened outside the stage machine. Timings are untouched. */
    private function refreshOutcome(AnalysisRun $run): void
    {
        $o = $this->outcome($run);
        $summary = $run->summary ?? [];
        $summary['outcome'] = array_diff_key($o, ['status' => 1, 'ai' => 1]);
        $run->update([
            'status' => $o['status'], 'ai_status' => $o['ai'], 'tasks_generated' => $o['generated'], 'duplicates_skipped' => $o['covered'], 'summary' => $summary,
            'error_summary' => $o['failed'] ? "{$o['failed']} task draft(s) could not be generated; evidence and opportunities were kept. Retry is available." : null,
        ]);
        TimeTracking::where('analysis_run_id', $run->id)->update(['tasks_generated' => $o['generated'], 'duplicates_skipped' => $o['covered']]);
    }

    private function finish(AnalysisRun $run, ?string $aiProblem = null): void
    {
        $run = $run->fresh();
        $o = $this->outcome($run);
        $status = $o['status'];
        $generated = $o['generated'];
        $failed = $o['failed'];
        $pending = $o['pending'];
        $covered = $o['covered'];
        $gscPartial = $run->gsc_status === 'partial';

        $summary = $run->summary ?? [];
        $summary['stages']['generating']['status'] ??= 'done';
        $summary['outcome'] = array_diff_key($o, ['status' => 1, 'ai' => 1]);
        $elapsed = $run->started_at ? (int) max(0, now()->diffInSeconds($run->started_at, true)) : null;

        $run->update([
            'status' => $status, 'stage' => 'done', 'ai_status' => $o['ai'], 'tasks_generated' => $generated, 'duplicates_skipped' => $covered, 'summary' => $summary,
            'error_summary' => $aiProblem ? Str::limit($aiProblem, 500) : ($failed ? "{$failed} task draft(s) could not be generated; evidence and opportunities were kept. Retry is available." : null),
            'finished_at' => now(), 'active_key' => null,
        ]);
        $this->stageDone($run->fresh(), 'generating', $failed + $pending ? 'partial' : 'done', "{$generated} task(s) created".($failed + $pending ? "; {$failed} failed, {$pending} pending." : '.'));

        TimeTracking::updateOrCreate(['analysis_run_id' => $run->id], [
            'client_id' => $run->client_id, 'user_id' => $run->user_id, 'cycle_label' => $run->current_start->format('d M').' – '.$run->current_end->format('d M Y'),
            'server_execution_seconds' => $elapsed, 'opportunities_detected' => $run->opportunities_count, 'tasks_generated' => $generated, 'duplicates_skipped' => $covered,
            'data_gaps' => collect($run->data_gaps ?? [])->pluck('message')->filter()->implode("\n") ?: null,
        ]);
        $run->client()->update(['last_analysis_at' => now()]);
        $this->log->log('analysis.finished', $status === 'completed' ? 'success' : 'failure', "Analysis #{$run->id} {$status}: {$run->opportunities_count} opportunities, {$generated} tasks".($gscPartial ? ' (GSC data partial)' : ''), ['status' => $status, 'ai_status' => $o['ai']], $run->client_id, $run);
    }

    private function fail(AnalysisRun $run, Throwable $e): void
    {
        $safe = match (true) {
            $e instanceof GscException, $e instanceof DataNotFinalException, $e instanceof \DomainException, $e instanceof InvalidArgumentException => $e->getMessage(),
            default => 'Unexpected error: '.Str::limit(preg_replace('/(key|token|secret|password)=\S+/i', '$1=[redacted]', $e->getMessage()), 200),
        };
        if (! ($e instanceof GscException || $e instanceof DataNotFinalException || $e instanceof \DomainException || $e instanceof InvalidArgumentException)) {
            report($e);
        }

        $stage = $run->stage;
        $summary = $run->summary ?? [];
        [$kind, $permanent] = $this->classify($e);
        // Provisional or incomplete source data is fetched again on retry, never re-validated as it is.
        $summary['failed_stage'] = ($e instanceof DataNotFinalException || ($e instanceof GscException && $e->isRetryable())) ? 'fetching' : $stage;
        $summary['failure_kind'] = $kind;
        $summary['permanent'] = $permanent;
        $summary['first_incomplete_date'] = $e instanceof DataNotFinalException ? $e->firstIncompleteDate : null;
        $run->update([
            'status' => 'failed', 'summary' => $summary, 'error_summary' => Str::limit($safe, 500), 'finished_at' => now(), 'active_key' => null,
            'gsc_status' => $stage === 'fetching' ? 'failed' : $run->gsc_status,
        ]);
        $this->stageDone($run->fresh(), $stage, 'failed', $safe);
        $run->client()->first() && $this->log->log('analysis.failed', 'failure', "Analysis #{$run->id} failed at {$stage}", ['error' => Str::limit($safe, 300)], $run->client_id, $run);
    }

    /**
     * Failure taxonomy used by the scheduler: which failures may be retried automatically.
     *
     * @return array{0:string,1:bool} [kind, permanent]
     */
    public function classify(Throwable $e): array
    {
        return match (true) {
            $e instanceof DataNotFinalException => ['data_not_final', false],
            $e instanceof GscException => ['gsc_'.$e->kind, ! $e->isRetryable()],
            $e instanceof \DomainException, $e instanceof InvalidArgumentException => ['invalid', true],
            $e instanceof QueryException => ['database', false],
            default => ['unexpected', false],
        };
    }

    // ------------------------------------------------------------------ helpers

    private function periods(AnalysisRun $run): ComparisonPeriods
    {
        return new ComparisonPeriods($run->current_start->toDateString(), $run->current_end->toDateString(), $run->previous_start->toDateString(), $run->previous_end->toDateString());
    }

    private function activeKey(Client $client): string
    {
        return 'client-'.$client->id;
    }

    private function stage(AnalysisRun $run, string $stage): void
    {
        $s = $run->summary ?? [];
        $s['stages'][$stage] = ($s['stages'][$stage] ?? []) + ['started_at' => now()->toIso8601String()];
        $s['stages'][$stage]['status'] = 'running';
        $run->update(['summary' => $s, 'stage' => $stage]);
    }

    private function stageDone(AnalysisRun $run, string $stage, string $status, ?string $note = null): void
    {
        $run = $run->fresh();
        $s = $run->summary ?? [];
        $s['stages'][$stage] = array_merge($s['stages'][$stage] ?? [], ['status' => $status, 'finished_at' => now()->toIso8601String(), 'note' => $note ? Str::limit($note, 300) : null]);
        $run->update(['summary' => $s]);
    }

    /** Release the lock of a run whose heartbeat stopped (browser closed, PHP timeout, crashed cron). */
    public function releaseStale(Client $client): void
    {
        $active = AnalysisRun::where('active_key', $this->activeKey($client))->first();
        if ($active && ($active->heartbeat_at ?? $active->updated_at)->lt(now()->subMinutes(config('analysis.stale_minutes')))) {
            $summary = $active->summary ?? [];
            $summary['failed_stage'] = $active->stage;
            $summary['failure_kind'] = 'interrupted';
            $summary['permanent'] = false;
            $active->update(['status' => 'failed', 'summary' => $summary, 'error_summary' => 'The analysis stopped responding and was released after '.config('analysis.stale_minutes').' minutes. It can be retried.', 'finished_at' => now(), 'active_key' => null]);
        }
    }

    /** Whether more tasks may still be generated for this run (cap = rules snapshot limit, never above the hard cap). */
    public function slotsLeft(AnalysisRun $run): int
    {
        $limit = min((int) ($run->rules_snapshot['effective']['task_limit'] ?? 3), (int) config('analysis.hard_task_cap'));
        $used = SeoTask::where('analysis_run_id', $run->id)->count() + SeoOpportunity::where('analysis_run_id', $run->id)->where('status', 'selected')->count();

        return max(0, $limit - $used);
    }
}
