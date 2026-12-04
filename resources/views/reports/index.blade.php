@php use App\Support\Format; @endphp
@php($filtered = collect($filters)->except(['a', 'b'])->filter(fn ($v) => $v !== null && $v !== '')->isNotEmpty())
<x-layouts.app title="Reports" active="reports.index">
    <x-page-header title="Reports" subtitle="Pilot results per analysis cycle. Task counts are live; time entries are typed in by people, never estimated.">
        <x-slot:actions><x-button variant="light-soft" href="{{ route('reports.export', request()->only(['client', 'from', 'to'])) }}" icon="download">Export CSV</x-button></x-slot:actions>
    </x-page-header>
    @if($errors->any())<x-alert type="danger"><ul class="mb-0">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></x-alert>@endif

    <x-card flush>
        <form method="GET" class="filter-bar" aria-label="Filter reports">
            <label class="visually-hidden" for="c">Client</label><select id="c" class="form-select" name="client" data-autosubmit><option value="">All clients</option>@foreach($clients as $c)<option value="{{ $c->id }}" @selected(($filters['client'] ?? null) == $c->id)>{{ $c->name }}</option>@endforeach</select>
            <label class="visually-hidden" for="f">From</label><input id="f" class="form-control" type="date" name="from" value="{{ $filters['from'] ?? '' }}" title="Recorded on or after">
            <label class="visually-hidden" for="t">To</label><input id="t" class="form-control" type="date" name="to" value="{{ $filters['to'] ?? '' }}" title="Recorded on or before">
            <button class="btn btn-light-soft" type="submit">Apply</button>
            @if($filtered)<a class="btn btn-link" href="{{ route('reports.index') }}">Clear</a>@endif
        </form>
        @if($rows->isEmpty())
            <x-empty-state icon="file-chart-column" :title="$filtered ? 'No cycles match these filters' : 'No analysis cycles recorded yet'" :text="$filtered ? 'Clear a filter to see more.' : 'A cycle appears here when an analysis finishes. Then you can record the manual and AI-assisted review time.'">
                @unless($filtered)<x-button href="{{ route('analysis.create') }}" icon="play">Run analysis</x-button>@endunless
            </x-empty-state>
        @else
            <div class="table-scroll"><table class="table app-table">
                <thead><tr><th>Cycle</th><th>Client</th><th class="num">Opps</th><th class="num">Tasks</th><th class="num">Accepted</th><th class="num">Edited</th><th class="num">Rejected</th><th class="num">Pending</th><th class="num">Duplicates</th><th class="num">Server time</th><th class="num">Manual</th><th class="num">AI-assisted</th><th class="num">Human review</th><th class="num">Saved</th><th></th></tr></thead>
                <tbody>
                @foreach($rows as $r)
                    <tr>
                        <td class="text-nowrap"><strong>{{ $r->cycle_label }}</strong>@if($r->analysis_run_id)<div class="cell-sub"><a href="{{ route('analysis.show', $r->analysis_run_id) }}">Analysis #{{ $r->analysis_run_id }}</a></div>@endif</td>
                        <td>{{ $r->client->name }}</td>
                        <td class="num">{{ $r->opportunities_detected }}</td><td class="num">{{ $r->tasks_generated }}</td>
                        <td class="num">{{ $r->accepted }}</td><td class="num">{{ $r->edited }}</td><td class="num">{{ $r->rejected }}</td><td class="num">{{ $r->pending }}</td><td class="num">{{ $r->duplicates_skipped }}</td>
                        <td class="num">{{ Format::duration($r->server_execution_seconds) }}</td>
                        <td class="num">{{ $r->manual_review_minutes === null ? '—' : Format::num($r->manual_review_minutes, 1).' min' }}</td>
                        <td class="num">{{ $r->ai_assisted_review_minutes === null ? '—' : Format::num($r->ai_assisted_review_minutes, 1).' min' }}</td>
                        <td class="num">{{ $r->human_review_minutes === null ? '—' : Format::num($r->human_review_minutes, 1).' min' }}</td>
                        <td class="num">@if($r->saved === null)<span class="muted-dash" title="Enter both manual and AI-assisted minutes (manual must be above 0)">n/a</span>@else<strong>{{ Format::signed($r->saved, 1) }} min</strong><div class="cell-sub">{{ Format::signed($r->saved_pct, 1) }}%</div>@endif</td>
                        <td><button class="btn btn-light-soft btn-sm" type="button" data-bs-toggle="collapse" data-bs-target="#te{{ $r->id }}" aria-expanded="false" aria-controls="te{{ $r->id }}"><x-icon name="pencil" /> Time</button></td>
                    </tr>
                    <tr class="collapse" id="te{{ $r->id }}"><td colspan="15" style="background:var(--app-surface-2)">
                        <form method="POST" action="{{ route('reports.time', $r) }}" class="row g-2 align-items-end p-2">@csrf @method('PUT')
                            <div class="col-6 col-md-3"><label class="form-label" for="m{{ $r->id }}">Manual review (min)</label><input class="form-control" id="m{{ $r->id }}" type="number" step="0.5" min="0" max="10080" name="manual_review_minutes" value="{{ $r->manual_review_minutes }}"></div>
                            <div class="col-6 col-md-3"><label class="form-label" for="a{{ $r->id }}">AI-assisted total (min)</label><input class="form-control" id="a{{ $r->id }}" type="number" step="0.5" min="0" max="10080" name="ai_assisted_review_minutes" value="{{ $r->ai_assisted_review_minutes }}"></div>
                            <div class="col-6 col-md-3"><label class="form-label" for="h{{ $r->id }}">Human review (min)</label><input class="form-control" id="h{{ $r->id }}" type="number" step="0.5" min="0" max="10080" name="human_review_minutes" value="{{ $r->human_review_minutes }}"></div>
                            <div class="col-6 col-md-3"><label class="form-label" for="n{{ $r->id }}">Notes</label><input class="form-control" id="n{{ $r->id }}" name="notes" maxlength="1000" value="{{ $r->notes }}"></div>
                            <div class="col-12 d-flex flex-wrap gap-2 align-items-center"><x-button icon="save" loading="Saving…">Save time entries</x-button><span class="small text-secondary">Time saved = manual − AI-assisted. Leave a field empty if it was not measured.</span></div>
                        </form></td></tr>
                @endforeach
                </tbody>
            </table></div>
            <div class="app-pagination"><span>Showing {{ $rows->firstItem() }}–{{ $rows->lastItem() }} of {{ number_format($rows->total()) }}</span>{{ $rows->links() }}</div>
        @endif
    </x-card>

    @if($options->count() >= 2)
    <x-card class="mt-3" title="Compare two cycles">
        <form method="GET" class="row g-2 align-items-end">
            @foreach(request()->only(['client', 'from', 'to']) as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
            <div class="col-md-4"><label class="form-label" for="ca">Cycle A</label><select class="form-select" id="ca" name="a">@foreach($options as $o)<option value="{{ $o->id }}" @selected(($filters['a'] ?? null) == $o->id)>{{ $o->client->name }} · {{ $o->cycle_label }}</option>@endforeach</select></div>
            <div class="col-md-4"><label class="form-label" for="cb">Cycle B</label><select class="form-select" id="cb" name="b">@foreach($options as $o)<option value="{{ $o->id }}" @selected(($filters['b'] ?? null) == $o->id)>{{ $o->client->name }} · {{ $o->cycle_label }}</option>@endforeach</select></div>
            <div class="col-md-4"><x-button variant="light-soft">Compare</x-button></div>
        </form>
        @if($compare)
            @php($A = $compare['a']) @php($B = $compare['b'])
            <div class="table-scroll mt-3"><table class="table app-table"><thead><tr><th>Measure</th><th class="num">A · {{ $A->cycle_label }}</th><th class="num">B · {{ $B->cycle_label }}</th><th class="num">B − A</th></tr></thead><tbody>
                @foreach([['Opportunities detected', 'opportunities_detected', 0], ['Tasks generated', 'tasks_generated', 0], ['Accepted', 'accepted', 0], ['Edited', 'edited', 0], ['Rejected', 'rejected', 0], ['Pending review', 'pending', 0], ['Duplicates skipped', 'duplicates_skipped', 0], ['Manual review (min)', 'manual_review_minutes', 1], ['AI-assisted (min)', 'ai_assisted_review_minutes', 1], ['Time saved (min)', 'saved', 1], ['Time saved (%)', 'saved_pct', 1]] as [$l, $k, $d])
                    @php($va = $A->{$k}) @php($vb = $B->{$k})
                    <tr><td>{{ $l }}</td><td class="num">{{ Format::num($va, $d) }}</td><td class="num">{{ Format::num($vb, $d) }}</td><td class="num">{{ ($va === null || $vb === null) ? '—' : Format::signed($vb - $va, $d) }}</td></tr>
                @endforeach
            </tbody></table></div>
        @endif
    </x-card>
    @endif
</x-layouts.app>
