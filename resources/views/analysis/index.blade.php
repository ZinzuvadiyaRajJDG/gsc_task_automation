@php use App\Support\Format; @endphp
@php($filtered = collect($filters)->filter(fn ($v) => $v !== null && $v !== '')->isNotEmpty())
<x-layouts.app title="Analysis History" active="analysis.index">
    <x-page-header title="Analysis History" subtitle="Every analysis cycle with its periods, outcome, AI status and any gaps or errors.">
        <x-slot:actions><x-button href="{{ route('analysis.create') }}" icon="play">Run analysis</x-button></x-slot:actions>
    </x-page-header>
    <x-card flush>
        <form method="GET" class="filter-bar" aria-label="Filter analysis history">
            <label class="visually-hidden" for="c">Client</label>
            <select id="c" class="form-select" name="client" data-autosubmit><option value="">All clients</option>@foreach($clients as $c)<option value="{{ $c->id }}" @selected(($filters['client'] ?? null) == $c->id)>{{ $c->name }}</option>@endforeach</select>
            <label class="visually-hidden" for="st">Status</label>
            <select id="st" class="form-select" name="status" data-autosubmit><option value="">Any status</option>@foreach(['queued' => 'Queued', 'running' => 'Running', 'completed' => 'Completed', 'partial' => 'Partially completed', 'failed' => 'Failed'] as $k => $l)<option value="{{ $k }}" @selected(($filters['status'] ?? null) === $k)>{{ $l }}</option>@endforeach</select>
            <label class="visually-hidden" for="tr">Trigger</label>
            <select id="tr" class="form-select" name="trigger" data-autosubmit><option value="">Manual or scheduled</option><option value="manual" @selected(($filters['trigger'] ?? null) === 'manual')>Manual</option><option value="scheduled" @selected(($filters['trigger'] ?? null) === 'scheduled')>Scheduled</option></select>
            <label class="visually-hidden" for="f">Started from</label><input id="f" class="form-control" type="date" name="from" value="{{ $filters['from'] ?? '' }}" title="Started on or after">
            <label class="visually-hidden" for="t">Started until</label><input id="t" class="form-control" type="date" name="to" value="{{ $filters['to'] ?? '' }}" title="Started on or before">
            <button class="btn btn-light-soft" type="submit">Apply</button>
            @if($filtered)<a class="btn btn-link" href="{{ route('analysis.index') }}">Clear</a>@endif
        </form>
        @if($rows->isEmpty())
            <x-empty-state icon="history" :title="$filtered ? 'No analyses match these filters' : 'No analyses yet'" :text="$filtered ? 'Clear a filter to see more.' : 'Run your first analysis from stored or freshly fetched Search Console data.'">
                @unless($filtered)<x-button href="{{ route('analysis.create') }}" icon="play">Run analysis</x-button>@endunless
            </x-empty-state>
        @else
            <div class="table-scroll"><table class="table app-table">
                <thead><tr><th>Run</th><th>Client</th><th>Periods analysed</th><th>Trigger</th><th>Status</th><th>AI</th><th class="num">Opportunities</th><th class="num">Tasks</th><th class="num">Duplicates</th><th>Started</th><th class="num">Duration</th><th>Gaps / errors</th></tr></thead>
                <tbody>
                @foreach($rows as $r)
                    @php([$st, $sl] = Format::analysisStatus($r->status, $r->stage)) @php([$at, $al] = Format::aiStatus($r->ai_status))
                    @php($dur = $r->started_at && $r->finished_at ? (int) $r->started_at->diffInSeconds($r->finished_at, true) : null)
                    <tr>
                        <td><a class="cell-title" href="{{ route('analysis.show', $r) }}">#{{ $r->id }}</a></td>
                        <td><span class="truncate-url" style="max-width:150px" title="{{ $r->client->name }}">{{ $r->client->name }}</span></td>
                        <td class="text-nowrap">{{ Format::date($r->current_start, 'd M') }} – {{ Format::date($r->current_end, 'd M Y') }}<div class="cell-sub">vs {{ Format::date($r->previous_start, 'd M') }} – {{ Format::date($r->previous_end, 'd M') }}</div></td>
                        <td>{{ ucfirst($r->trigger) }}<div class="cell-sub">{{ $r->user?->name ?? ($r->trigger === 'scheduled' ? 'system' : '—') }}</div></td>
                        <td><x-badge :tone="$st">{{ $sl }}</x-badge></td>
                        <td><x-badge :tone="$at">{{ $al }}</x-badge></td>
                        <td class="num">{{ $r->opportunities_count }}</td><td class="num">{{ $r->tasks_generated }}</td><td class="num">{{ $r->duplicates_skipped }}</td>
                        <td class="text-nowrap">{{ Format::dateTime($r->started_at ?? $r->created_at) }}</td>
                        <td class="num">{{ Format::duration($dur) }}</td>
                        <td class="small" style="max-width:260px">
                            @if($r->error_summary)<span class="text-danger">{{ \Illuminate\Support\Str::limit($r->error_summary, 90) }}</span>@elseif(count($r->data_gaps ?? []))<span class="text-secondary">{{ count($r->data_gaps) }} data gap(s)</span>@else<span class="text-secondary">—</span>@endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            <div class="app-pagination"><span>Showing {{ $rows->firstItem() }}–{{ $rows->lastItem() }} of {{ number_format($rows->total()) }}</span>{{ $rows->links() }}</div>
        @endif
    </x-card>
</x-layouts.app>
