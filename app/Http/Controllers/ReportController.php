<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\SeoTask;
use App\Models\TimeTracking;
use App\Services\ActivityLogger;
use App\Services\Reports\TimeSavings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Step 28: pilot time tracking and per-cycle reports. Task counts are always computed live from the tasks table. */
class ReportController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $f = $request->validate(['client' => ['nullable', 'integer'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'a' => ['nullable', 'integer'], 'b' => ['nullable', 'integer']]);
        $rows = $this->rows($user, $f)->paginate(15)->withQueryString();
        $stats = $this->taskStats($rows->getCollection()->pluck('analysis_run_id')->filter()->all());
        $rows->getCollection()->transform(fn ($r) => $this->decorate($r, $stats));

        $compare = null;
        if (($f['a'] ?? null) && ($f['b'] ?? null)) {
            $pair = TimeTracking::query()->accessibleBy($user)->with('client:id,name')->whereIn('id', [$f['a'], $f['b']])->get()->keyBy('id');
            if ($pair->count() === 2 || (($f['a'] == $f['b']) && $pair->count() === 1)) {
                $s = $this->taskStats($pair->pluck('analysis_run_id')->filter()->all());
                $compare = ['a' => $this->decorate($pair[$f['a']], $s), 'b' => $this->decorate($pair[$f['b']], $s)];
            }
        }

        return view('reports.index', [
            'rows' => $rows, 'filters' => $f, 'compare' => $compare,
            'clients' => Client::accessibleBy($user)->orderBy('name')->get(['id', 'name']),
            'options' => TimeTracking::query()->accessibleBy($user)->with('client:id,name')->latest('id')->limit(100)->get(['id', 'client_id', 'cycle_label']),
        ]);
    }

    public function saveTime(Request $request, TimeTracking $timeTracking): RedirectResponse
    {
        $this->authorize('view', $timeTracking->client);
        $data = $request->validate([
            'manual_review_minutes' => ['nullable', 'numeric', 'min:0', 'max:10080'], 'ai_assisted_review_minutes' => ['nullable', 'numeric', 'min:0', 'max:10080'],
            'human_review_minutes' => ['nullable', 'numeric', 'min:0', 'max:10080'], 'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $before = $timeTracking->only(array_keys($data));
        $timeTracking->update($data);
        app(ActivityLogger::class)->log('report.time_saved', 'success', "Time entries updated for cycle #{$timeTracking->id}", ['before' => $before, 'after' => $data], $timeTracking->client_id, $timeTracking, $request->user()->id);

        return back()->with('status', 'Time entries saved.');
    }

    public function export(Request $request): StreamedResponse
    {
        $user = $request->user();
        $f = $request->validate(['client' => ['nullable', 'integer'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        $rows = $this->rows($user, $f)->get();
        $stats = $this->taskStats($rows->pluck('analysis_run_id')->filter()->all());
        $tasks = SeoTask::query()->accessibleBy($user)->whereIn('analysis_run_id', $rows->pluck('analysis_run_id')->filter()->all() ?: [0])->get(['id', 'analysis_run_id', 'task_uid'])->groupBy('analysis_run_id');
        app(ActivityLogger::class)->log('report.export', 'info', 'Exported pilot report CSV', ['rows' => $rows->count()], null, null, $user->id);

        $head = ['Cycle', 'Client', 'Analysis ID', 'Opportunities detected', 'Tasks generated', 'Accepted', 'Edited', 'Rejected', 'Pending review', 'Duplicates skipped', 'Server execution (s)', 'Manual review (min)', 'AI-assisted (min)', 'Human review (min)', 'Time saved (min)', 'Time saved (%)', 'Task links', 'Data gaps', 'Notes'];

        return response()->streamDownload(function () use ($rows, $stats, $tasks, $head) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $head);
            foreach ($rows as $r) {
                $d = $this->decorate($r, $stats);
                $links = ($tasks[$r->analysis_run_id] ?? collect())->map(fn ($t) => $t->task_uid.' '.route('tasks.show', $t))->implode('; ');
                fputcsv($out, array_map([self::class, 'safe'], [
                    $r->cycle_label, $r->client->name, $r->analysis_run_id, $r->opportunities_detected, $r->tasks_generated, $d->accepted, $d->edited, $d->rejected, $d->pending, $r->duplicates_skipped,
                    $r->server_execution_seconds, $r->manual_review_minutes, $r->ai_assisted_review_minutes, $r->human_review_minutes, $d->saved, $d->saved_pct, $links, $r->data_gaps, $r->notes,
                ]));
            }
            fclose($out);
        }, 'pilot-report-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Neutralise spreadsheet formula injection in exported cells. */
    public static function safe(mixed $v): mixed
    {
        return is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$v : $v;
    }

    private function rows($user, array $f)
    {
        return TimeTracking::query()->accessibleBy($user)->with('client:id,name')
            ->when($f['client'] ?? null, fn ($q, $v) => $q->where('time_tracking.client_id', $v))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->whereDate('time_tracking.created_at', '>=', $v))
            ->when($f['to'] ?? null, fn ($q, $v) => $q->whereDate('time_tracking.created_at', '<=', $v))
            ->latest('time_tracking.id');
    }

    /** @return Collection<int,array{accepted:int,edited:int,rejected:int,pending:int}> keyed by analysis run */
    private function taskStats(array $runIds): Collection
    {
        if (! $runIds) {
            return collect();
        }

        return SeoTask::whereIn('analysis_run_id', $runIds)->selectRaw('analysis_run_id, review_status, count(*) c')->groupBy('analysis_run_id', 'review_status')->get()
            ->groupBy('analysis_run_id')->map(fn ($g) => [
                'accepted' => (int) $g->where('review_status', 'accepted')->sum('c'), 'edited' => (int) $g->where('review_status', 'edited')->sum('c'),
                'rejected' => (int) $g->where('review_status', 'rejected')->sum('c'), 'pending' => (int) $g->where('review_status', 'pending')->sum('c'),
            ]);
    }

    private function decorate(TimeTracking $r, Collection $stats): TimeTracking
    {
        $s = $stats[$r->analysis_run_id] ?? ['accepted' => 0, 'edited' => 0, 'rejected' => 0, 'pending' => 0];
        $t = TimeSavings::calculate($r->manual_review_minutes, $r->ai_assisted_review_minutes);
        $r->setAttribute('accepted', $s['accepted'])->setAttribute('edited', $s['edited'])->setAttribute('rejected', $s['rejected'])->setAttribute('pending', $s['pending'])
            ->setAttribute('saved', $t['saved'])->setAttribute('saved_pct', $t['percent']);

        return $r;
    }
}
