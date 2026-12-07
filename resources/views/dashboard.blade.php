@php use App\Support\Format; @endphp
@php
    $pct = fn ($n, $d) => $d > 0 ? $n / $d * 100 : 0;
    $cur = $totals['current'] ?? null; $prev = $totals['previous'] ?? null;
    $chartData = $run ? ['labels' => $daily['labels'], 'tooltips' => $daily['tooltips'],
        'metrics' => ['clicks' => $daily['metrics']['clicks'], 'impressions' => $daily['metrics']['impressions']],
        'defaultMetric' => 'clicks', 'names' => ['current' => 'Current week', 'previous' => 'Previous week']] : null;
@endphp
<x-layouts.app title="Dashboard" active="dashboard" :client-selector="true" :current-client="$selected">
    <x-page-header title="Dashboard" subtitle="Overview of your clients and their latest Search Console data.">
        <x-slot:actions>
            @can('create', App\Models\Client::class)<x-button variant="light-soft" href="{{ route('clients.create') }}" icon="plus">Add client</x-button>@endcan
            <x-button variant="light-soft" href="{{ route('opportunities.index') }}" icon="lightbulb">View opportunities</x-button>
            <x-button variant="light-soft" href="{{ route('tasks.index', ['state' => 'pending']) }}" icon="list-checks">Review pending tasks @if($taskStates['pending'])<span class="badge text-bg-warning ms-1">{{ $taskStates['pending'] }}</span>@endif</x-button>
            <x-button href="{{ route('analysis.create', $selected ? ['client' => $selected->id] : []) }}" icon="play">Run analysis</x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- Client overview --}}
    <div class="row g-3">
        <div class="col-sm-6 col-xl-3"><div class="app-card kpi-card kpi--primary">
            <div class="kpi-label">Total clients</div><div class="kpi-value">{{ $stats['total'] }}</div>
            <div class="kpi-foot"><span>{{ $stats['total'] - $stats['active'] }} inactive</span><a class="kpi-link" href="{{ route('clients.index') }}">View more</a></div></div></div>
        <div class="col-sm-6 col-xl-3"><div class="app-card kpi-card kpi--success">
            <div class="kpi-ring"><div><div class="kpi-label">Active clients</div><div class="kpi-value">{{ $stats['active'] }}</div></div><x-ring :value="$pct($stats['active'], $stats['total'])" label="{{ $stats['active'] }} of {{ $stats['total'] }} clients are active" /></div>
            <div class="kpi-foot"><span>{{ $stats['active'] }} of {{ $stats['total'] }}</span><a class="kpi-link" href="{{ route('clients.index', ['status' => 'active']) }}">View more</a></div></div></div>
        <div class="col-sm-6 col-xl-3"><div class="app-card kpi-card kpi--warning">
            <div class="kpi-ring"><div><div class="kpi-label">GSC connected</div><div class="kpi-value">{{ $stats['connected'] }}</div></div><x-ring :value="$pct($stats['connected'], $stats['total'])" label="{{ $stats['connected'] }} of {{ $stats['total'] }} properties connected" /></div>
            <div class="kpi-foot"><span>{{ $stats['connected'] }} of {{ $stats['total'] }} properties</span><a class="kpi-link" href="{{ route('clients.index', ['connection' => 'connected']) }}">View more</a></div></div></div>
        <div class="col-sm-6 col-xl-3"><div class="app-card kpi-card kpi--neutral">
            <div class="kpi-label">Latest data fetch</div><div class="kpi-value" style="font-size:1.25rem">{{ $stats['latest_fetch'] ? Format::ago($stats['latest_fetch']) : 'No fetch yet' }}</div>
            <div class="kpi-foot"><span>{{ $stats['latest_fetch'] ? Format::dateTime($stats['latest_fetch']) : 'Fetch data from GSC Performance' }}</span></div></div></div>
    </div>

    @if($clients->isEmpty())
        <x-card class="mt-3"><x-empty-state icon="building-2" title="No clients yet" :text="auth()->user()->isAdmin() ? 'Add your first client, then connect Google Search Console to see real performance data here.' : 'You have not been assigned to a client yet. Ask an administrator for access.'">
            @can('create', App\Models\Client::class)<x-button href="{{ route('clients.create') }}" icon="plus">Add client</x-button>@endcan
        </x-empty-state></x-card>
    @else
        {{-- Latest performance for the selected client --}}
        <div class="d-flex flex-wrap align-items-baseline justify-content-between mt-4 mb-2">
            <h2 class="fs-6 fw-semibold mb-0">{{ $selected->name }} — latest collected week</h2>
            @if($run)<span class="small text-secondary">Snapshot #{{ $run->id }} · {{ Format::date($run->current_start) }} – {{ Format::date($run->current_end) }} vs {{ Format::date($run->previous_start) }} – {{ Format::date($run->previous_end) }} · fetched {{ Format::ago($run->finished_at) }}</span>@endif
        </div>
        @if(!$run)
            <x-card><x-empty-state icon="database" title="No Search Console data collected yet" :text="$selected->gscConnection?->isConnected() ? 'Open GSC Performance and click “Fetch data”.' : 'Connect this client’s Search Console property first.'">
                <x-button variant="light-soft" href="{{ $selected->gscConnection?->isConnected() ? route('gsc.performance', ['client' => $selected->id]) : route('clients.show', $selected) }}">{{ $selected->gscConnection?->isConnected() ? 'Go to GSC Performance' : 'Connect Search Console' }}</x-button>
            </x-empty-state></x-card>
        @else
            <div class="row g-3">
                @foreach([['Clicks', 'clicks', fn ($v) => Format::int($v), 'primary'], ['Impressions', 'impressions', fn ($v) => Format::int($v), 'success'], ['CTR', 'ctr', fn ($v) => Format::ctr($v), 'warning'], ['Average position', 'position', fn ($v) => Format::position($v), 'neutral']] as [$label, $key, $fmt, $tone])
                    @php($c = $cur?->{$key}) @php($p = $prev?->{$key})
                    <div class="col-sm-6 col-xl-3"><div class="app-card kpi-card kpi--{{ $tone }}">
                        <div class="kpi-label">{{ $label }}</div><div class="kpi-value">{{ $c === null ? '—' : $fmt($c) }}</div>
                        <div class="kpi-foot"><span>Prev. {{ $p === null ? '—' : $fmt($p) }}</span>
                            @if($key === 'ctr')<x-delta :value="($c !== null && $p !== null) ? ($c - $p) * 100 : null" suffix=" pp" :decimals="2" />
                            @elseif($key === 'position')<x-delta :value="($c !== null && $p !== null) ? $c - $p : null" suffix="" :lower-is-better="true" />
                            @else<x-delta :value="Format::pctChange($c, $p)" />@endif
                        </div></div></div>
                @endforeach
            </div>
            @unless($run->completeness['is_complete'] ?? false)
                <x-alert type="warning" class="mt-3 mb-0">This snapshot includes dates that were not final in Search Console when it was fetched.</x-alert>
            @endunless
        @endif

        <div class="row g-3 mt-0">
            <div class="col-xl-8">
                <x-card title="Weekly performance" :subtitle="$run ? 'Daily clicks — current vs previous week' : 'No data yet'">
                    @if($run)
                        <x-slot:actions>
                            <span class="legend-dot" style="--c:var(--app-primary)">Current</span><span class="legend-dot" style="--c:var(--app-warning)">Previous</span>
                            <div class="seg" role="group" aria-label="Chart metric">
                                @foreach(['clicks' => 'Clicks', 'impressions' => 'Impressions'] as $m => $l)<button type="button" data-chart-metric="{{ $m }}" class="{{ $m === 'clicks' ? 'active' : '' }}" aria-pressed="{{ $m === 'clicks' ? 'true' : 'false' }}">{{ $l }}</button>@endforeach
                            </div>
                        </x-slot:actions>
                        <div class="chart-box chart-box--sm"><canvas role="img" aria-label="Daily clicks and impressions, current versus previous week"
                            data-line-chart='@json($chartData)'></canvas></div>
                        <details class="mt-2"><summary class="small fw-semibold" style="cursor:pointer">Chart data as a table</summary>
                            <div class="table-scroll mt-2"><table class="table app-table"><thead><tr><th>Day</th><th class="num">Clicks (current)</th><th class="num">Clicks (previous)</th><th class="num">Impr. (current)</th><th class="num">Impr. (previous)</th></tr></thead><tbody>
                            @foreach($daily['labels'] as $i => $l)<tr><td>{{ $daily['tooltips'][$i] }}</td><td class="num">{{ Format::int($daily['metrics']['clicks']['current'][$i]) }}</td><td class="num">{{ Format::int($daily['metrics']['clicks']['previous'][$i]) }}</td><td class="num">{{ Format::int($daily['metrics']['impressions']['current'][$i]) }}</td><td class="num">{{ Format::int($daily['metrics']['impressions']['previous'][$i]) }}</td></tr>@endforeach
                            </tbody></table></div></details>
                    @else
                        <x-empty-state icon="chart-line" title="Nothing to chart yet" text="The weekly chart appears after the first successful data fetch." />
                    @endif
                </x-card>
            </div>
            <div class="col-xl-4">
                <x-card title="Recent activity" subtitle="Latest events on your clients">
                    @if($activity->isEmpty())
                        <x-empty-state icon="history" title="No activity yet" text="Events such as client changes and data fetches will appear here." />
                    @else
                        <ol class="timeline">
                            @foreach($activity as $a)
                                <li><span class="t-dot {{ $a->status === 'success' ? 'success' : ($a->status === 'failure' ? 'danger' : '') }}"><x-icon :name="$a->status === 'failure' ? 'triangle-alert' : (str_starts_with($a->event, 'gsc.') ? 'chart-line' : (str_starts_with($a->event, 'client.') ? 'building-2' : 'circle-dot'))" /></span>
                                    <div class="t-title">{{ $a->description ?? $a->event }}</div>
                                    <div class="t-meta">{{ $a->client?->name ? $a->client->name.' · ' : '' }}{{ $a->user?->name ?? 'System' }} · {{ Format::ago($a->created_at) }}</div></li>
                            @endforeach
                        </ol>
                    @endif
                </x-card>
            </div>
        </div>

        {{-- Synchronisation status --}}
        <x-card class="mt-3" title="Synchronisation status" subtitle="Latest collection attempt per client" flush>
            <div class="table-scroll"><table class="table app-table">
                <thead><tr><th>Client</th><th>GSC connection</th><th>Property</th><th>Last successful fetch</th><th>Latest attempt</th><th>Data</th></tr></thead>
                <tbody>
                @foreach($clients as $c)
                    @php([$ct, $cl] = Format::gscStatus($c->gscStatus()))
                    @php($lr = $lastRuns->get($c->id))
                    <tr>
                        <td><a class="cell-title" href="{{ route('clients.show', $c) }}">{{ $c->name }}</a>@if(!$c->isActive()) <x-badge tone="neutral">Inactive</x-badge>@endif</td>
                        <td><x-badge :tone="$ct">{{ $cl }}</x-badge></td>
                        <td class="mono">{{ $c->gsc_property ?? '—' }}</td>
                        <td>{{ $c->last_data_fetch_at ? Format::dateTime($c->last_data_fetch_at) : '—' }}</td>
                        <td>@if($lr)@php([$rt, $rl] = Format::runStatus($lr->status))<x-badge :tone="$rt">{{ $rl }}</x-badge> <span class="cell-sub">{{ Format::ago($lr->started_at) }}</span>@else<span class="text-secondary">—</span>@endif</td>
                        <td>@if($lr && $lr->hasUsableData())@if($lr->completeness['is_complete'] ?? false)<x-badge tone="success">Final</x-badge>@else<x-badge tone="warning">Not final</x-badge>@endif @else —@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        </x-card>

        {{-- SEO analysis overview (real data from the latest finished analysis per client and from the tasks table) --}}
        <div class="row g-3 mt-0">
            <div class="col-xl-4">
                <x-card title="Opportunities" subtitle="Latest finished analysis per client">
                    @php($oppTotal = array_sum($oppTypes))
                    @if($oppTotal === 0)
                        <p class="small text-secondary mb-0">No opportunities in the latest analyses. Run an analysis to detect them; a result of zero is valid.</p>
                    @else
                        <ul class="list-unstyled mb-3">@foreach(config('seo.categories') as $k => $l)<li class="d-flex justify-content-between py-1"><a href="{{ route('opportunities.index', ['type' => $k]) }}">{{ $l }}</a><strong>{{ $oppTypes[$k] }}</strong></li>@endforeach</ul>
                        <div class="small fw-semibold mb-1">By priority</div>
                        <div class="d-flex gap-2 flex-wrap">@foreach(['high' => 'danger', 'medium' => 'warning', 'low' => 'neutral'] as $k => $tone)<a href="{{ route('opportunities.index', ['priority' => $k]) }}"><x-badge :tone="$tone">{{ ucfirst($k) }} {{ $oppPriorities[$k] }}</x-badge></a>@endforeach</div>
                    @endif
                </x-card>
            </div>
            <div class="col-xl-4">
                <x-card title="Tasks" subtitle="All clients you can access">
                    <ul class="list-unstyled mb-0">@foreach(['pending' => 'Pending review', 'approved' => 'Approved', 'in_progress' => 'In progress', 'completed' => 'Completed', 'rejected' => 'Rejected'] as $k => $l)<li class="d-flex justify-content-between py-1"><a href="{{ route('tasks.index', ['state' => $k]) }}">{{ $l }}</a><strong>{{ $taskStates[$k] }}</strong></li>@endforeach</ul>
                </x-card>
            </div>
            <div class="col-xl-4">
                <x-card title="Automation" subtitle="Weekly schedule">
                    @php($eng = app(\App\Services\Automation\AutomationEngine::class))
                    @php($as = $eng->settings())
                    @php($ah = $eng->health($as))
                    <p class="small mb-2"><x-badge :tone="$as->enabled ? 'success' : 'neutral'">{{ $as->enabled ? 'On' : 'Off' }}</x-badge>
                        <x-badge :tone="['healthy' => 'success', 'stale' => 'danger', 'unknown' => 'warning'][$ah['state']]">Cron: {{ $ah['label'] }}</x-badge></p>
                    <p class="small text-secondary mb-1">{{ $as->enabled ? 'Next run '.$eng->nextSlot($as)->format('D j M, H:i T').'.' : 'Weekly runs are switched off.' }} Last successful run: {{ $as->last_success_at ? $as->last_success_at->setTimezone($as->timezone)->format('j M Y, H:i') : 'none yet' }}.</p>
                    @if(auth()->user()->isAdmin())<a class="small" href="{{ route('settings.automation') }}">Automation settings</a>@endif
                </x-card>
            </div>
        </div>
        <div class="row g-3 mt-0">
            <div class="col-xl-6">
                <x-card title="Keywords close to page 1" subtitle="Ranking just outside the top 10 · latest analysis per client" flush>
                    @if($topRanking->isEmpty())<p class="small text-secondary p-3 mb-0">No keyword ranking opportunities in the latest analyses.</p>@else
                        <div class="table-scroll"><table class="table app-table"><thead><tr><th>Keyword</th><th class="num">Position</th><th class="num">Impressions</th><th>Priority</th></tr></thead><tbody>@foreach($topRanking as $o)@php([$pt, $pl] = Format::priority($o->priority))
                            <tr><td><a href="{{ route('opportunities.show', $o) }}">{{ \Illuminate\Support\Str::limit($o->entity, 60) }}</a><div class="cell-sub">{{ $o->client->name }}</div></td><td class="num">{{ Format::position($o->current_metrics['position'] ?? null) }}@if(($o->changes['position_change'] ?? null) !== null)<div class="cell-sub">was {{ Format::position($o->previous_metrics['position'] ?? null) }}</div>@endif</td><td class="num">{{ Format::num($o->current_metrics['impressions'] ?? null) }}</td><td><x-badge :tone="$pt">{{ $pl }}</x-badge></td></tr>@endforeach</tbody></table></div>
                        <div class="p-2 px-3 small"><a href="{{ route('opportunities.index', ['type' => 'ranking_opportunity']) }}">All keyword opportunities</a></div>@endif
                </x-card>
            </div>
            <div class="col-xl-6">
                <x-card title="Pages losing visibility" subtitle="Impressions, clicks and position all down · latest analysis per client" flush>
                    @if($topDeclines->isEmpty())<p class="small text-secondary p-3 mb-0">No declining pages in the latest analyses.</p>@else
                        <div class="table-scroll"><table class="table app-table"><thead><tr><th>Page</th><th class="num">Impressions</th><th class="num">Clicks</th><th class="num">Position</th></tr></thead><tbody>@foreach($topDeclines as $o)
                            <tr><td><a href="{{ route('opportunities.show', $o) }}">{{ \Illuminate\Support\Str::limit($o->entity, 60) }}</a><div class="cell-sub">{{ $o->client->name }}</div></td><td class="num">{{ Format::num($o->current_metrics['impressions'] ?? null) }}<div class="cell-sub">was {{ Format::num($o->previous_metrics['impressions'] ?? null) }}</div></td><td class="num">{{ Format::num($o->current_metrics['clicks'] ?? null) }}<div class="cell-sub">was {{ Format::num($o->previous_metrics['clicks'] ?? null) }}</div></td><td class="num">{{ Format::position($o->current_metrics['position'] ?? null) }}<div class="cell-sub">was {{ Format::position($o->previous_metrics['position'] ?? null) }}</div></td></tr>@endforeach</tbody></table></div>
                        <div class="p-2 px-3 small"><a href="{{ route('opportunities.index', ['type' => 'page_decline']) }}">All declining pages</a></div>@endif
                </x-card>
            </div>
        </div>
        <div class="row g-3 mt-0">
            <div class="col-xl-6">
                <x-card title="Recent analyses" flush>
                    @if($recentRuns->isEmpty())<p class="small text-secondary p-3 mb-0">No analyses yet.</p>@else
                        <div class="table-scroll"><table class="table app-table"><tbody>@foreach($recentRuns as $r)@php([$st, $sl] = Format::analysisStatus($r->status, $r->stage))
                            <tr><td><a href="{{ route('analysis.show', $r) }}">#{{ $r->id }}</a> {{ $r->client->name }}<div class="cell-sub">{{ Format::date($r->current_start, 'd M') }} – {{ Format::date($r->current_end, 'd M Y') }}</div></td><td><x-badge :tone="$st">{{ $sl }}</x-badge></td><td class="num">{{ $r->opportunities_count }} opp · {{ $r->tasks_generated }} task(s)</td></tr>@endforeach</tbody></table></div>@endif
                </x-card>
            </div>
            <div class="col-xl-6">
                <x-card title="Recent tasks" flush>
                    @if($recentTasks->isEmpty())<p class="small text-secondary p-3 mb-0">No tasks yet.</p>@else
                        <div class="table-scroll"><table class="table app-table"><tbody>@foreach($recentTasks as $t)@php([$tt, $tl] = Format::taskState($t->review_status, $t->execution_status))
                            <tr><td><a href="{{ route('tasks.show', $t) }}">{{ $t->task_uid }}</a> {{ \Illuminate\Support\Str::limit($t->title, 60) }}<div class="cell-sub">{{ $t->client->name }}</div></td><td><x-badge :tone="$tt">{{ $tl }}</x-badge></td></tr>@endforeach</tbody></table></div>@endif
                </x-card>
            </div>
        </div>
    @endif
</x-layouts.app>
