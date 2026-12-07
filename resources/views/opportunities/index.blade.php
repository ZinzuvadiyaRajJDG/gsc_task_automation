@php use App\Support\Format; @endphp
@php
    $filtered = collect($filters)->except(['sort', 'dir'])->filter(fn ($v) => $v !== null && $v !== '')->isNotEmpty();
    $m = fn ($o) => $o->changes ?? [];
@endphp
<x-layouts.app title="SEO Opportunities" active="opportunities.index">
    <x-page-header title="SEO Opportunities" subtitle="Deterministic findings detected from Search Console data. Numbers come from stored snapshots, never from AI.">
        <x-slot:actions><x-button href="{{ route('analysis.create') }}" icon="play">Run analysis</x-button></x-slot:actions>
    </x-page-header>

    <div class="row g-3">
        <div class="col-6 col-md-4 col-xl-2"><div class="app-card kpi-card" style="--kpi-color:var(--app-primary)"><div class="kpi-label">All opportunities</div><div class="kpi-value">{{ Format::num($summary['total']) }}</div><div class="kpi-foot"><span>{{ $summary['priorities']['high'] }} high · {{ $summary['priorities']['medium'] }} medium · {{ $summary['priorities']['low'] }} low</span></div></div></div>
        @foreach($categories as $key => $label)
            <div class="col-6 col-md-4 col-xl-2"><div class="app-card kpi-card" style="--kpi-color:var(--app-{{ ['indexing_issue' => 'danger', 'markup_issue' => 'warning', 'ranking_opportunity' => 'success', 'page_decline' => 'danger', 'click_decline' => 'warning', 'low_ctr' => 'primary', 'growing_impressions' => 'muted'][$key] ?? 'muted' }})"><div class="kpi-label">{{ $label }}</div><div class="kpi-value">{{ Format::num($summary['types'][$key]) }}</div>
                <div class="kpi-foot"><a href="{{ request()->fullUrlWithQuery(['type' => $key, 'page' => null]) }}">Filter</a></div></div></div>
        @endforeach
    </div>

    <x-card class="mt-3" flush>
        <form method="GET" class="filter-bar" role="search" aria-label="Filter opportunities">
            <div class="search"><x-icon name="search" /><label class="visually-hidden" for="s">Search page or query</label><input id="s" class="form-control" type="search" name="search" value="{{ $filters['search'] ?? '' }}" placeholder="Search page or query"></div>
            <label class="visually-hidden" for="fc">Client</label>
            <select id="fc" class="form-select" name="client" data-autosubmit><option value="">All clients</option>@foreach($clients as $c)<option value="{{ $c->id }}" @selected(($filters['client'] ?? null) == $c->id)>{{ $c->name }}</option>@endforeach</select>
            <label class="visually-hidden" for="ft">Category</label>
            <select id="ft" class="form-select" name="type" data-autosubmit><option value="">All categories</option>@foreach($categories as $k => $l)<option value="{{ $k }}" @selected(($filters['type'] ?? null) === $k)>{{ $l }}</option>@endforeach</select>
            <label class="visually-hidden" for="fp">Priority</label>
            <select id="fp" class="form-select" name="priority" data-autosubmit><option value="">Any priority</option>@foreach(['high' => 'High', 'medium' => 'Medium', 'low' => 'Low'] as $k => $l)<option value="{{ $k }}" @selected(($filters['priority'] ?? null) === $k)>{{ $l }}</option>@endforeach</select>
            <label class="visually-hidden" for="fs">Status</label>
            <select id="fs" class="form-select" name="status" data-autosubmit><option value="">Any status</option>@foreach(['detected' => 'Detected', 'selected' => 'Selected for a task', 'task_created' => 'Task created', 'covered' => 'Covered by open task', 'skipped' => 'Not selected'] as $k => $l)<option value="{{ $k }}" @selected(($filters['status'] ?? null) === $k)>{{ $l }}</option>@endforeach</select>
            <label class="visually-hidden" for="ff">Current period ends from</label><input id="ff" class="form-control" type="date" name="from" value="{{ $filters['from'] ?? '' }}" title="Current period ends on or after">
            <label class="visually-hidden" for="fto">Current period ends until</label><input id="fto" class="form-control" type="date" name="to" value="{{ $filters['to'] ?? '' }}" title="Current period ends on or before">
            <input type="hidden" name="sort" value="{{ $sort }}"><input type="hidden" name="dir" value="{{ $dir }}">
            <button class="btn btn-light-soft" type="submit">Apply</button>
            @if($filtered)<a class="btn btn-link" href="{{ route('opportunities.index') }}">Clear</a>@endif
        </form>

        @if($rows->isEmpty())
            <x-empty-state icon="lightbulb" :title="$filtered ? 'No opportunities match these filters' : 'No opportunities yet'" :text="$filtered ? 'Clear a filter to see more.' : 'Run an analysis for a client with stored Search Console data. A clean result with no opportunities is also valid.'">
                @unless($filtered)<x-button href="{{ route('analysis.create') }}" icon="play">Run analysis</x-button>@endunless
            </x-empty-state>
        @else
            <div class="table-scroll"><table class="table app-table">
                <thead><tr>
                    <x-sort-th col="entity" label="Page / query" :sort="$sort" :dir="$dir" />
                    <th scope="col">Client</th>
                    <x-sort-th col="type" label="Category" :sort="$sort" :dir="$dir" />
                    <x-sort-th col="clicks" label="Δ clicks" :sort="$sort" :dir="$dir" num />
                    <th scope="col" class="num">Impressions</th><th scope="col" class="num">CTR</th><th scope="col" class="num">Position</th>
                    <x-sort-th col="priority_score" label="Priority" :sort="$sort" :dir="$dir" />
                    <x-sort-th col="status" label="Status" :sort="$sort" :dir="$dir" />
                    <x-sort-th col="detected" label="Detected" :sort="$sort" :dir="$dir" />
                </tr></thead>
                <tbody>
                @foreach($rows as $o)
                    @php([$pt, $pl] = Format::priority($o->priority)) @php([$gt, $gl] = Format::generation($o->status, $o->generation_status))
                    @php($c = $o->current_metrics ?? []) @php($p = $o->previous_metrics ?? []) @php($ch = $o->changes ?? [])
                    <tr>
                        <td class="url"><a class="cell-title" href="{{ route('opportunities.show', $o) }}"><span class="truncate-url" style="max-width:340px" title="{{ $o->entity }}">{{ $o->entity }}</span></a><div class="cell-sub">{{ ucfirst($o->entity_type) }}@if($o->related_page && $o->entity_type === 'query') · ranks on <span class="truncate-url" style="max-width:220px">{{ $o->related_page }}</span>@endif</div></td>
                        <td><span class="truncate-url" style="max-width:150px" title="{{ $o->client->name }}">{{ $o->client->name }}</span></td>
                        <td>{{ Format::typeShort($o->type) }}</td>
                        <td class="num">{{ Format::num($p['clicks'] ?? null) }} → {{ Format::num($c['clicks'] ?? null) }}<div class="cell-sub">{{ isset($ch['clicks_pct']) ? Format::signed($ch['clicks_pct'], 1).'%' : 'n/a' }}</div></td>
                        <td class="num">{{ Format::num($p['impressions'] ?? null) }} → {{ Format::num($c['impressions'] ?? null) }}</td>
                        <td class="num">{{ isset($c['ctr_pct']) ? Format::num($c['ctr_pct'], 2).'%' : '—' }}</td>
                        <td class="num">{{ Format::num($c['position'] ?? null, 1) }}@if(isset($ch['position_change']))<div class="cell-sub">{{ Format::signed($ch['position_change'], 1) }}</div>@endif</td>
                        <td><x-badge :tone="$pt">{{ $pl }}</x-badge><div class="cell-sub">score {{ Format::num($o->priority_score, 1) }}</div></td>
                        <td><x-badge :tone="$gt">{{ $gl }}</x-badge></td>
                        <td class="text-nowrap">{{ Format::date($o->created_at) }}<div class="cell-sub">{{ Format::date($o->current_start, 'd M') }} – {{ Format::date($o->current_end, 'd M') }}</div></td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            <div class="app-pagination"><span>Showing {{ $rows->firstItem() }}–{{ $rows->lastItem() }} of {{ number_format($rows->total()) }}</span>{{ $rows->links() }}</div>
        @endif
    </x-card>
</x-layouts.app>
