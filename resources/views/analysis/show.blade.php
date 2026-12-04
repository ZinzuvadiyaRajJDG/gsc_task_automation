@php use App\Support\Format; @endphp
@php
    [$st, $sl] = Format::analysisStatus($run->status, $run->stage); [$at, $al] = Format::aiStatus($run->ai_status);
    $totals = $run->summary['totals'] ?? null; $outcome = $run->summary['outcome'] ?? null;
    $rules = $run->rules_snapshot['effective'] ?? [];
    $dur = $run->started_at && $run->finished_at ? (int) $run->started_at->diffInSeconds($run->finished_at, true) : null;
    $stageIcon = ['done' => 'circle-check', 'partial' => 'triangle-alert', 'failed' => 'circle-alert', 'running' => 'loader-circle', 'pending' => 'circle-dot'];
    $stageTone = ['done' => 'success', 'partial' => 'warning', 'failed' => 'danger', 'running' => 'primary', 'pending' => 'neutral'];
@endphp
<x-layouts.app title="Analysis #{{ $run->id }}" active="analysis.index">
    <x-page-header :title="'Analysis #'.$run->id" :subtitle="$run->client->name.' · '.Format::date($run->current_start).' – '.Format::date($run->current_end).' vs '.Format::date($run->previous_start).' – '.Format::date($run->previous_end)">
        <x-slot:actions>
            <x-button variant="light-soft" href="{{ route('analysis.index') }}" icon="arrow-left">History</x-button>
            @if($canRetry && $canRun)
                <form method="POST" action="{{ route('analysis.retry', $run) }}">@csrf<x-button icon="refresh-cw" loading="Retrying…">Retry {{ $run->status === 'failed' ? 'failed stage' : 'failed drafts' }}</x-button></form>
            @endif
        </x-slot:actions>
    </x-page-header>

    <div id="runBanner" data-flash>
        @if($run->error_summary)<x-alert type="{{ $run->status === 'failed' ? 'danger' : 'warning' }}" id="runError">{{ $run->error_summary }}</x-alert>@endif
    </div>

    <div class="row g-3">
        <div class="col-xl-8">
            <x-card title="Progress" subtitle="Each stage reflects work the server actually performed">
                <x-slot:actions><span id="runBadge"><x-badge :tone="$st">{{ $sl }}</x-badge></span></x-slot:actions>
                <div data-analysis-runner data-advance-url="{{ route('analysis.advance', $run) }}" data-autostart="{{ (! $terminal && $canRun) ? '1' : '0' }}" data-terminal="{{ $terminal ? '1' : '0' }}">
                    <ol class="stage-list" id="stageList" aria-live="polite">
                        @foreach($stages as $s)
                            <li data-stage="{{ $s['key'] }}" class="stage stage--{{ $s['status'] }}">
                                <span class="stage__icon"><x-icon :name="$stageIcon[$s['status']]" /></span>
                                <div class="stage__body"><div class="stage__title">{{ $s['label'] }}</div>
                                    <div class="stage__note" data-note>{{ $s['note'] ?? ($s['status'] === 'pending' ? 'Waiting' : ($s['status'] === 'running' ? 'In progress…' : '')) }}</div></div>
                                <span class="stage__time" data-time>{{ $s['seconds'] !== null ? Format::duration($s['seconds']) : '' }}</span>
                            </li>
                        @endforeach
                    </ol>
                    @if(! $terminal && $canRun)
                        <div class="d-flex flex-wrap gap-2 align-items-center mt-3" id="runControls">
                            <span class="small text-secondary" id="runHint">Working… keep this page open. If it stops, press Continue; progress is saved after every stage.</span>
                            <button type="button" class="btn btn-light-soft btn-sm" id="runContinue" hidden>Continue</button>
                        </div>
                    @elseif(! $terminal)
                        <p class="small text-secondary mt-3 mb-0">This analysis is still running. Only people with access to the client can continue it.</p>
                    @endif
                </div>
            </x-card>

            <x-card class="mt-3" title="Summary">
                <div class="row g-3 text-center">
                    <div class="col-6 col-md-3"><div class="cell-sub">Opportunities</div><div class="fs-4 fw-semibold" id="sumOpp">{{ $run->opportunities_count }}</div></div>
                    <div class="col-6 col-md-3"><div class="cell-sub">Tasks drafted</div><div class="fs-4 fw-semibold" id="sumTasks">{{ $run->tasks_generated }}</div></div>
                    <div class="col-6 col-md-3"><div class="cell-sub">Duplicates covered</div><div class="fs-4 fw-semibold">{{ $run->duplicates_skipped }}</div></div>
                    <div class="col-6 col-md-3"><div class="cell-sub">Duration</div><div class="fs-4 fw-semibold">{{ Format::duration($dur) }}</div></div>
                </div>
                <dl class="kv mt-3 mb-0">
                    <dt>Status</dt><dd><x-badge :tone="$st">{{ $sl }}</x-badge></dd>
                    <dt>AI drafting</dt><dd><x-badge :tone="$at">{{ $al }}</x-badge>@if($outcome && $outcome['failed'])<span class="small text-secondary"> · {{ $outcome['failed'] }} failed</span>@endif</dd>
                    <dt>Search Console</dt><dd>{{ $run->gsc_status ? ucfirst($run->gsc_status) : '—' }}@if($run->gsc_fetch_run_id) · snapshot #{{ $run->gsc_fetch_run_id }}@endif</dd>
                    <dt>Trigger</dt><dd>{{ ucfirst($run->trigger) }}@if($run->user) · {{ $run->user->name }}@endif · started {{ Format::dateTime($run->started_at ?? $run->created_at) }}</dd>
                    @if($run->retry_count)<dt>Retries</dt><dd>{{ $run->retry_count }} of {{ config('analysis.max_run_retries') }}</dd>@endif
                </dl>
            </x-card>

            @if($totals)
                <x-card class="mt-3" title="Property totals" subtitle="Computed from Search Console property-level data, not by summing rows" flush>
                    <div class="table-scroll"><table class="table app-table"><thead><tr><th>Metric</th><th class="num">Previous</th><th class="num">Current</th><th class="num">Change</th></tr></thead><tbody>
                        @foreach([['Clicks', 'clicks', 0], ['Impressions', 'impressions', 0], ['CTR (%)', 'ctr_pct', 2], ['Average position', 'position', 1]] as [$l, $k, $d])
                            <tr><td>{{ $l }}</td><td class="num">{{ Format::num($totals['previous'][$k] ?? null, $d) }}</td><td class="num">{{ Format::num($totals['current'][$k] ?? null, $d) }}</td>
                                <td class="num">@if($k === 'ctr_pct')<x-delta :value="$totals['changes']['ctr_pp'] ?? null" suffix=" pp" :decimals="2" />@elseif($k === 'position')<x-delta :value="$totals['changes']['position_change'] ?? null" suffix="" :decimals="1" :lower-is-better="true" />@else<x-delta :value="$totals['changes'][$k.'_pct'] ?? null" />@endif</td></tr>
                        @endforeach
                    </tbody></table></div>
                </x-card>
            @endif

            <x-card class="mt-3" title="Opportunities" :subtitle="$opportunities->count().' shown, ranked by priority'" flush>
                @if($opportunities->isEmpty())
                    <x-empty-state icon="lightbulb" :title="$terminal ? 'No opportunities met the rules' : 'Not detected yet'" :text="$terminal ? 'Nothing crossed the configured thresholds for these periods. That is a valid result, not an error.' : 'Detection has not run yet.'" />
                @else
                    <div class="table-scroll"><table class="table app-table"><thead><tr><th>#</th><th>Page / query</th><th>Category</th><th>Priority</th><th>Status</th></tr></thead><tbody>
                        @foreach($opportunities as $o)
                            @php([$pt, $pl] = Format::priority($o->priority)) @php([$gt, $gl] = Format::generation($o->status, $o->generation_status))
                            <tr><td>{{ $o->rank ?? '—' }}</td><td class="url"><a href="{{ route('opportunities.show', $o) }}"><span class="truncate-url" style="max-width:360px" title="{{ $o->entity }}">{{ $o->entity }}</span></a></td><td>{{ Format::typeShort($o->type) }}</td><td><x-badge :tone="$pt">{{ $pl }}</x-badge></td><td><x-badge :tone="$gt">{{ $gl }}</x-badge>@if($o->generation_error)<div class="cell-sub text-danger">{{ \Illuminate\Support\Str::limit($o->generation_error, 80) }}</div>@endif</td></tr>
                        @endforeach
                    </tbody></table></div>
                @endif
            </x-card>

            @if($tasks->isNotEmpty())
                <x-card class="mt-3" title="Tasks drafted in this cycle" flush>
                    <div class="table-scroll"><table class="table app-table"><thead><tr><th>Task</th><th>Title</th><th>Priority</th><th>State</th></tr></thead><tbody>
                        @foreach($tasks as $t)@php([$tt, $tl] = Format::taskState($t->review_status, $t->execution_status)) @php([$pt, $pl] = Format::priority($t->priority))
                            <tr><td><a href="{{ route('tasks.show', $t) }}">{{ $t->task_uid }}</a></td><td>{{ $t->title }}</td><td><x-badge :tone="$pt">{{ $pl }}</x-badge></td><td><x-badge :tone="$tt">{{ $tl }}</x-badge></td></tr>
                        @endforeach
                    </tbody></table></div>
                </x-card>
            @endif
        </div>

        <div class="col-xl-4">
            @if($run->data_gaps)
                <x-card title="Data gaps" :subtitle="count($run->data_gaps).' recorded'">
                    <ul class="small ps-3 mb-0">@foreach($run->data_gaps as $g)<li class="mb-1"><strong>{{ str_replace('_', ' ', $g['type'] ?? 'gap') }}</strong>: {{ $g['message'] ?? '' }}</li>@endforeach</ul>
                </x-card>
            @endif
            <x-card class="{{ $run->data_gaps ? 'mt-3' : '' }}" title="Rules used" subtitle="Snapshot taken when the analysis started">
                @if($rules)
                    <dl class="kv small" style="grid-template-columns:1fr auto">
                        @foreach(\App\Services\Analysis\RuleSet::definitions() as $k => $d)
                            @continue($k === 'critical_urls')
                            <dt>{{ $d['label'] }}</dt><dd class="text-end">{{ is_array($rules[$k] ?? null) ? implode(', ', array_map(fn ($x) => config("seo.categories.$x") ?? $x, $rules[$k])) : ($rules[$k] ?? '—') }}</dd>
                        @endforeach
                        <dt>Critical URLs</dt><dd class="text-end">{{ count($rules['critical_urls'] ?? []) }}</dd>
                    </dl>
                @else<p class="small text-secondary mb-0">No snapshot recorded.</p>@endif
            </x-card>
            <x-card class="mt-3" title="Gemini requests" subtitle="Latest {{ $aiLogs->count() }} for this analysis" flush>
                @if($aiLogs->isEmpty())<p class="small text-secondary p-3 mb-0">No Gemini requests were made.</p>
                @else
                    <div class="table-scroll"><table class="table app-table small"><thead><tr><th>When</th><th>Status</th><th class="num">ms</th></tr></thead><tbody>
                        @foreach($aiLogs as $l)<tr><td class="text-nowrap">{{ Format::dateTime($l->requested_at ?? $l->created_at) }}<div class="cell-sub">{{ $l->model }}</div></td><td><x-badge :tone="$l->status === 'success' ? 'success' : 'danger'">{{ $l->status }}</x-badge>@if($l->error_message)<div class="cell-sub">{{ \Illuminate\Support\Str::limit($l->error_message, 70) }}</div>@endif</td><td class="num">{{ $l->duration_ms ?? '—' }}</td></tr>@endforeach
                    </tbody></table></div>
                @endif
            </x-card>
            <x-card class="mt-3" title="Activity">
                @if($activity->isEmpty())<p class="small text-secondary mb-0">No activity recorded.</p>
                @else<ul class="timeline">@foreach($activity as $a)<li><span class="t-dot {{ $a->status === 'failure' ? 'danger' : ($a->status === 'success' ? 'success' : '') }}"><x-icon name="{{ $a->status === 'failure' ? 'circle-alert' : 'circle-check' }}" /></span><div class="t-title">{{ $a->description }}</div><div class="t-meta">{{ Format::dateTime($a->created_at) }}@if($a->user) · {{ $a->user->name }}@endif</div></li>@endforeach</ul>@endif
            </x-card>
        </div>
    </div>
</x-layouts.app>
