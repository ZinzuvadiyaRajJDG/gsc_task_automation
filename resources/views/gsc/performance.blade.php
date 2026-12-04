@php use App\Support\Format; @endphp
@php
    $conn = $client?->gscConnection;
    $connected = $conn?->isConnected();
    $qs = fn (array $extra = []) => array_merge(request()->except(['page']), $extra);
    $chartData = $run ? ['labels' => $daily['labels'], 'tooltips' => $daily['tooltips'], 'metrics' => $daily['metrics'], 'defaultMetric' => 'clicks', 'names' => ['current' => 'Current period', 'previous' => 'Previous period']] : null;
    $cell = function ($v, $fmt) { return $v === null ? '<span class="muted-dash" title="No row returned for this period (not treated as zero)">—</span>' : e($fmt($v)); };
@endphp
<x-layouts.app title="GSC Performance" active="gsc" :client-selector="true" :current-client="$client">
    <x-page-header title="GSC Performance" subtitle="Search Console data for the selected client, compared across two seven-day periods.">
        @if($run)
            <x-slot:actions>
                <div class="dropdown">
                    <button class="btn btn-light-soft" data-bs-toggle="dropdown" aria-expanded="false"><x-icon name="download" /> Export CSV <x-icon name="chevron-down" /></button>
                    <ul class="dropdown-menu dropdown-menu-end">
                        @foreach(['pages' => 'Pages', 'queries' => 'Queries', 'daily' => 'Daily property data', 'totals' => 'Property totals'] as $t => $l)
                            <li><a class="dropdown-item" href="{{ route('gsc.export', ['client' => $client->id, 'run' => $run->id, 'type' => $t]) }}"><x-icon name="download" /> {{ $l }}</a></li>
                        @endforeach
                    </ul>
                </div>
            </x-slot:actions>
        @endif
    </x-page-header>

    @if(!$client)
        <x-card><x-empty-state icon="building-2" title="No client available" text="There is no client to show. Administrators can add one on the Clients page; team members need to be assigned to a client.">
            @can('create', App\Models\Client::class)<x-button href="{{ route('clients.create') }}" icon="plus">Add client</x-button>@endcan
        </x-empty-state></x-card>
    @else
    <x-card title="Data collection" :subtitle="$client->name.' · reporting timezone '.config('gsc.reporting_timezone').' · latest final date '.$latestFinal">
        <x-slot:actions>
            @if($connected)<x-badge tone="success">Connected</x-badge>@else <x-badge tone="neutral">Not connected</x-badge>@endif
        </x-slot:actions>

        @if($errors->any())
            <x-alert type="danger"><strong>Check the dates:</strong><ul>@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></x-alert>
        @endif
        @if($dateErrors)
            <x-alert type="warning"><strong>These dates cannot be used:</strong><ul>@foreach($dateErrors as $e)<li>{{ $e }}</li>@endforeach</ul></x-alert>
        @endif

        <form method="GET" action="{{ route('gsc.performance') }}" id="periodForm" data-period-form>
            <input type="hidden" name="client" value="{{ $client->id }}">
            <div class="row g-3 align-items-end">
                <div class="col-6 col-md-3 col-xl"><label class="form-label" for="current_start">Current start</label><input class="form-control" type="date" id="current_start" name="current_start" value="{{ old('current_start', $periods->currentStart) }}" required></div>
                <div class="col-6 col-md-3 col-xl"><label class="form-label" for="current_end">Current end</label><input class="form-control" type="date" id="current_end" name="current_end" value="{{ old('current_end', $periods->currentEnd) }}" required></div>
                <div class="col-6 col-md-3 col-xl"><label class="form-label" for="previous_start">Previous start</label><input class="form-control" type="date" id="previous_start" name="previous_start" value="{{ old('previous_start', $periods->previousStart) }}" required></div>
                <div class="col-6 col-md-3 col-xl"><label class="form-label" for="previous_end">Previous end</label><input class="form-control" type="date" id="previous_end" name="previous_end" value="{{ old('previous_end', $periods->previousEnd) }}" required></div>
                <div class="col-6 col-md-4 col-xl-2"><label class="form-label" for="search_type">Search type</label>
                    <select class="form-select" id="search_type" name="search_type">@foreach(config('gsc.search_types') as $t)<option value="{{ $t }}" @selected($searchType === $t)>{{ $t === 'web' ? 'Web' : ucfirst($t) }}</option>@endforeach</select></div>
                <div class="col-12 col-xl-auto d-flex flex-wrap gap-2">
                    <button class="btn btn-light-soft" type="submit"><x-icon name="eye" /> View stored data</button>
                    @if($connected && $client->isActive() && auth()->user()->can('fetchData', $client))
                        <button class="btn btn-primary" type="submit" form="fetchForm" data-loading-text="Fetching from Google…"><x-icon name="refresh-cw" /> Fetch data</button>
                    @endif
                </div>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-3 mt-3">
                <div class="form-check mb-0"><input class="form-check-input" type="checkbox" id="iqp" name="include_query_pages" value="1" @checked(old('include_query_pages'))><label class="form-check-label" for="iqp">Also collect query ↔ page associations <span class="text-secondary">(larger request; needed for page-level query analysis)</span></label></div>
                <a class="small ms-auto" href="{{ route('gsc.performance', ['client' => $client->id]) }}">Reset to latest complete weeks</a>
            </div>
        </form>
        <form method="POST" action="{{ route('gsc.fetch') }}" id="fetchForm">
            @csrf
            <input type="hidden" name="client_id" value="{{ $client->id }}">
            @foreach(['search_type' => $searchType, 'current_start' => $periods->currentStart, 'current_end' => $periods->currentEnd, 'previous_start' => $periods->previousStart, 'previous_end' => $periods->previousEnd] as $k => $v)
                <input type="hidden" name="{{ $k }}" value="{{ old($k, $v) }}">
            @endforeach
            <input type="hidden" name="include_query_pages" value="{{ old('include_query_pages', 0) }}">
        </form>
    </x-card>

    @if(!$connected)
        <x-card class="mt-3"><x-empty-state icon="plug" title="Search Console is not connected" text="Connect this client's Search Console property before collecting data.">
            <x-button href="{{ route('clients.show', $client) }}" icon="link">Go to client</x-button>
        </x-empty-state></x-card>
    @elseif(!$run && !$dateErrors)
        <x-card class="mt-3"><x-empty-state icon="database" title="No stored data for these dates" text="Nothing has been fetched for this client, search type and date selection yet. Click “Fetch data” to collect it from Google Search Console.">
            @if($lastRun ?? null)
                @php([$lt, $ll] = Format::runStatus($lastRun->status))
                <p class="small mb-0">Most recent attempt: <x-badge :tone="$lt">{{ $ll }}</x-badge> {{ Format::ago($lastRun->started_at) }}@if($lastRun->error_message) — {{ $lastRun->error_message }}@endif</p>
            @endif
        </x-empty-state></x-card>
    @elseif($run)
        @php($comp = $run->completeness ?? [])
        @php($gaps = $run->data_gaps ?? [])
        @php([$rt, $rl] = Format::runStatus($run->status))
        <div class="app-card mt-3 p-3 d-flex flex-wrap align-items-center gap-3">
            <div><span class="text-secondary small d-block">Last synchronised</span><strong>{{ Format::dateTime($run->finished_at) }}</strong> <span class="text-secondary small">({{ Format::ago($run->finished_at) }})</span></div>
            <div><span class="text-secondary small d-block">Snapshot</span><strong>#{{ $run->id }}</strong> <x-badge :tone="$rt">{{ $rl }}</x-badge></div>
            <div><span class="text-secondary small d-block">Data completeness</span>
                @if($comp['is_complete'] ?? false)<x-badge tone="success">Final data</x-badge>@else<x-badge tone="warning">Not final</x-badge>@endif</div>
            <div><span class="text-secondary small d-block">Property</span><span class="mono">{{ $run->property_identifier }}</span></div>
            <div class="ms-auto"><span class="text-secondary small d-block">Gaps recorded</span><strong>{{ count($gaps) }}</strong></div>
        </div>

        @if(!($comp['is_complete'] ?? false))
            <x-alert type="warning" class="mt-3 mb-0"><strong>Some selected dates are not final in Search Console yet</strong> (latest final date: {{ $comp['latest_final_date'] ?? $latestFinal }}@if($comp['first_incomplete_date'] ?? null); first incomplete day reported by the API: {{ $comp['first_incomplete_date'] }}@endif). Numbers may still change; do not finalise findings on this data.</x-alert>
        @endif
        @if($gaps)
            <details class="app-card mt-3 p-3"><summary class="fw-semibold" style="cursor:pointer">Data gaps and completeness notes ({{ count($gaps) }})</summary>
                <ul class="mt-2 mb-0 small">@foreach($gaps as $g)<li><strong>{{ str_replace('_', ' ', $g['type']) }}</strong> ({{ $g['period'] }}{{ isset($g['dataset']) ? ', '.$g['dataset'] : '' }}): {{ $g['message'] }}@if(!empty($g['dates'])) <span class="mono">{{ implode(', ', $g['dates']) }}</span>@endif</li>@endforeach</ul></details>
        @endif

        {{-- Property-level totals --}}
        @php($cur = $totals['current']) @php($prev = $totals['previous'])
        <div class="row g-3 mt-0">
            @foreach([
                ['Clicks', 'clicks', fn ($v) => Format::int($v), false, 'primary'],
                ['Impressions', 'impressions', fn ($v) => Format::int($v), false, 'success'],
                ['CTR', 'ctr', fn ($v) => Format::ctr($v), false, 'warning'],
                ['Average position', 'position', fn ($v) => Format::position($v), true, 'neutral'],
            ] as [$label, $key, $fmt, $lowerBetter, $tone])
                @php($c = $cur?->{$key}) @php($p = $prev?->{$key})
                <div class="col-sm-6 col-xl-3">
                    <div class="app-card kpi-card kpi--{{ $tone }}">
                        <div class="kpi-label">{{ $label }} <span class="text-secondary fw-normal small">property total</span></div>
                        <div class="kpi-value">{{ $c === null ? '—' : $fmt($c) }}</div>
                        <div class="kpi-foot">
                            <span>Previous: {{ $p === null ? '—' : $fmt($p) }}</span>
                            @if($key === 'ctr')
                                <x-delta :value="($c !== null && $p !== null) ? ($c - $p) * 100 : null" suffix=" pp" :decimals="2" note="Percentage-point change" />
                            @elseif($key === 'position')
                                <x-delta :value="($c !== null && $p !== null) ? $c - $p : null" suffix="" :decimals="1" :lower-is-better="true" />
                            @else
                                <x-delta :value="Format::pctChange($c, $p)" note="No valid previous value to compare" />
                            @endif
                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        {{-- Daily chart --}}
        <x-card class="mt-3" title="Daily performance" :subtitle="Format::date($run->current_start).' – '.Format::date($run->current_end).' vs '.Format::date($run->previous_start).' – '.Format::date($run->previous_end)">
            <x-slot:actions>
                <span class="legend-dot" style="--c:var(--app-primary)">Current</span><span class="legend-dot" style="--c:var(--app-warning)">Previous</span>
                <div class="seg" role="group" aria-label="Chart metric">
                    @foreach(['clicks' => 'Clicks', 'impressions' => 'Impressions', 'ctr' => 'CTR', 'position' => 'Position'] as $m => $l)
                        <button type="button" data-chart-metric="{{ $m }}" class="{{ $m === 'clicks' ? 'active' : '' }}" aria-pressed="{{ $m === 'clicks' ? 'true' : 'false' }}">{{ $l }}</button>
                    @endforeach
                </div>
            </x-slot:actions>
            <div class="chart-box"><canvas role="img" aria-label="Daily clicks, impressions, CTR and position for the current and previous period. A data table follows the chart."
                data-line-chart='@json($chartData)'></canvas></div>
            <details class="mt-3"><summary class="small fw-semibold" style="cursor:pointer">View chart data as a table</summary>
                <div class="table-scroll mt-2"><table class="table app-table">
                    <thead><tr><th>Period</th><th>Date</th><th class="num">Clicks</th><th class="num">Impressions</th><th class="num">CTR</th><th class="num">Position</th></tr></thead>
                    <tbody>@foreach($dailyRows as $d)<tr><td>{{ ucfirst($d->period) }}</td><td>{{ $d->data_date->format('D d M Y') }}@if($d->is_incomplete) <x-badge tone="warning">Not final</x-badge>@endif</td><td class="num">{{ Format::int($d->clicks) }}</td><td class="num">{{ Format::int($d->impressions) }}</td><td class="num">{{ Format::ctr($d->ctr) }}</td><td class="num">{{ Format::position($d->position) }}</td></tr>@endforeach</tbody>
                </table></div></details>
        </x-card>

        {{-- Pages / Queries --}}
        <x-card class="mt-3" flush>
            <div class="app-tabs" role="tablist">
                <a href="{{ route('gsc.performance', $qs(['tab' => 'pages', 'sort' => null, 'dir' => null, 'search' => null])) }}" class="{{ $tab === 'pages' ? 'active' : '' }}" role="tab" aria-selected="{{ $tab === 'pages' ? 'true' : 'false' }}">Pages</a>
                <a href="{{ route('gsc.performance', $qs(['tab' => 'queries', 'sort' => null, 'dir' => null, 'search' => null])) }}" class="{{ $tab === 'queries' ? 'active' : '' }}" role="tab" aria-selected="{{ $tab === 'queries' ? 'true' : 'false' }}">Queries</a>
            </div>
            <form method="GET" class="filter-bar" role="search" aria-label="Filter {{ $tab }}">
                @foreach(request()->only(['client', 'current_start', 'current_end', 'previous_start', 'previous_end', 'search_type']) as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
                <input type="hidden" name="tab" value="{{ $tab }}">
                <div class="search"><x-icon name="search" /><label class="visually-hidden" for="es">Search {{ $tab }}</label><input id="es" class="form-control" type="search" name="search" value="{{ request('search') }}" placeholder="Search {{ $tab }}"></div>
                <label class="visually-hidden" for="mi">Minimum impressions</label>
                <input id="mi" class="form-control" type="number" min="0" name="min_impressions" value="{{ request('min_impressions') }}" placeholder="Min. impressions" style="max-width:170px">
                <label class="visually-hidden" for="pr">Presence</label>
                <select id="pr" class="form-select" name="presence" data-autosubmit>
                    <option value="">All rows</option>
                    <option value="both" @selected(request('presence') === 'both')>In both periods</option>
                    <option value="new" @selected(request('presence') === 'new')>New in current period</option>
                    <option value="missing" @selected(request('presence') === 'missing')>Missing from current period</option>
                </select>
                <button class="btn btn-light-soft" type="submit">Apply</button>
                @if(request()->hasAny(['search', 'min_impressions', 'presence']))<a class="btn btn-link" href="{{ route('gsc.performance', $qs(['search' => null, 'min_impressions' => null, 'presence' => null])) }}">Clear</a>@endif
            </form>

            @if($rows->isEmpty())
                <x-empty-state icon="search" :title="request()->hasAny(['search', 'min_impressions', 'presence']) ? 'No rows match these filters' : 'No '.$tab.' rows were returned'"
                    :text="request()->hasAny(['search', 'min_impressions', 'presence']) ? 'Clear a filter to see more.' : 'Search Console returned no '.$tab.' data for this selection.'" />
            @else
                <div class="table-scroll"><table class="table app-table">
                    <thead>
                        <tr>
                            <x-sort-th col="label" :label="$tab === 'pages' ? 'Page' : 'Query'" :sort="$sort" :dir="$dir" />
                            <x-sort-th col="cur_clicks" label="Clicks" :sort="$sort" :dir="$dir" num />
                            <x-sort-th col="prev_clicks" label="Prev. clicks" :sort="$sort" :dir="$dir" num />
                            <x-sort-th col="change_clicks" label="Δ clicks" :sort="$sort" :dir="$dir" num />
                            <x-sort-th col="cur_impressions" label="Impr." :sort="$sort" :dir="$dir" num />
                            <x-sort-th col="prev_impressions" label="Prev. impr." :sort="$sort" :dir="$dir" num />
                            <x-sort-th col="cur_ctr" label="CTR" :sort="$sort" :dir="$dir" num />
                            <x-sort-th col="prev_ctr" label="Prev. CTR" :sort="$sort" :dir="$dir" num />
                            <x-sort-th col="cur_position" label="Pos." :sort="$sort" :dir="$dir" num />
                            <x-sort-th col="prev_position" label="Prev. pos." :sort="$sort" :dir="$dir" num />
                        </tr>
                    </thead>
                    <tbody>
                    @foreach($rows as $r)
                        <tr>
                            <td class="url"><span class="truncate-url" style="max-width:420px" title="{{ $r->label }}">{{ $r->label }}</span>
                                @if($r->cur_impressions !== null && $r->prev_impressions === null)<x-badge tone="primary" class="ms-1">New</x-badge>@elseif($r->cur_impressions === null)<x-badge tone="neutral" class="ms-1">Not in current</x-badge>@endif</td>
                            <td class="num">{!! $cell($r->cur_clicks, fn ($v) => Format::int($v)) !!}</td>
                            <td class="num">{!! $cell($r->prev_clicks, fn ($v) => Format::int($v)) !!}</td>
                            <td class="num">@if($r->cur_clicks !== null && $r->prev_clicks !== null)<x-delta :value="(float) ($r->cur_clicks - $r->prev_clicks)" suffix="" :decimals="0" />@else<span class="muted-dash" title="Needs a row in both periods">—</span>@endif</td>
                            <td class="num">{!! $cell($r->cur_impressions, fn ($v) => Format::int($v)) !!}</td>
                            <td class="num">{!! $cell($r->prev_impressions, fn ($v) => Format::int($v)) !!}</td>
                            <td class="num">{!! $cell($r->cur_ctr, fn ($v) => Format::ctr($v)) !!}</td>
                            <td class="num">{!! $cell($r->prev_ctr, fn ($v) => Format::ctr($v)) !!}</td>
                            <td class="num">{!! $cell($r->cur_position, fn ($v) => Format::position($v)) !!}</td>
                            <td class="num">{!! $cell($r->prev_position, fn ($v) => Format::position($v)) !!}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
                <div class="app-pagination"><span>Showing {{ $rows->firstItem() }}–{{ $rows->lastItem() }} of {{ number_format($rows->total()) }} {{ $tab }}</span>{{ $rows->links() }}</div>
            @endif
        </x-card>
    @endif
    @endif
</x-layouts.app>
