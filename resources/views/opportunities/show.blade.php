@php use App\Support\Format; @endphp
@php
    [$pt, $pl] = Format::priority($o->priority); [$gt, $gl] = Format::generation($o->status, $o->generation_status);
    $c = $o->current_metrics ?? []; $p = $o->previous_metrics ?? []; $ch = $o->changes ?? [];
    $metric = [
        ['Clicks', 'clicks', fn ($v) => Format::num($v), 'clicks_pct', false],
        ['Impressions', 'impressions', fn ($v) => Format::num($v), 'impressions_pct', false],
        ['CTR', 'ctr_pct', fn ($v) => $v === null ? '—' : Format::num($v, 2).'%', null, false],
        ['Average position', 'position', fn ($v) => Format::num($v, 1), null, true],
    ];
@endphp
<x-layouts.app title="Opportunity #{{ $o->id }}" active="opportunities.index">
    <x-page-header :title="Format::typeLabel($o->type)" :subtitle="$o->client->name.' · detected '.Format::dateTime($o->created_at)">
        <x-slot:actions>
            <x-button variant="light-soft" href="{{ route('opportunities.index') }}" icon="arrow-left">All opportunities</x-button>
            @if($task)<x-button href="{{ route('tasks.show', $task) }}" icon="list-checks">Open {{ $task->task_uid }}</x-button>@endif
        </x-slot:actions>
    </x-page-header>

    <div class="row g-3">
        <div class="col-xl-8">
            <x-card title="Finding" :subtitle="ucfirst($o->entity_type)">
                <x-slot:actions><x-badge :tone="$pt">{{ $pl }} priority</x-badge><x-badge :tone="$gt">{{ $gl }}</x-badge></x-slot:actions>
                <p class="mono mb-1" style="word-break:break-all">{{ $o->entity }}</p>
                @if($o->related_page)<p class="small text-secondary">Confirmed page from collected query×page data: <span class="mono" style="word-break:break-all">{{ $o->related_page }}</span></p>@endif
                <p class="mb-0">{{ $o->detection_reason }}</p>
            </x-card>

            <x-card class="mt-3" title="Evidence" :subtitle="'Current '.Format::date($o->current_start).' – '.Format::date($o->current_end).' vs previous '.Format::date($o->previous_start).' – '.Format::date($o->previous_end)" flush>
                <div class="table-scroll"><table class="table app-table">
                    <thead><tr><th>Metric</th><th class="num">Previous</th><th class="num">Current</th><th class="num">Change</th></tr></thead>
                    <tbody>
                    @foreach($metric as [$label, $key, $fmt, $pctKey, $lowerBetter])
                        <tr><td>{{ $label }}</td><td class="num">{{ $fmt($p[$key] ?? null) }}</td><td class="num">{{ $fmt($c[$key] ?? null) }}</td>
                            <td class="num">
                                @if($key === 'clicks' || $key === 'impressions')
                                    <x-delta :value="$ch[$pctKey] ?? null" note="Undefined: the previous value is zero or missing" /> <span class="cell-sub d-block">{{ Format::signed($ch[$key.'_abs'] ?? null) }}</span>
                                @elseif($key === 'ctr_pct')
                                    <x-delta :value="$ch['ctr_pp'] ?? null" suffix=" pp" :decimals="2" />
                                @else
                                    <x-delta :value="$ch['position_change'] ?? null" suffix="" :decimals="1" :lower-is-better="true" /><span class="cell-sub d-block">lower is better</span>
                                @endif
                            </td></tr>
                    @endforeach
                    </tbody>
                </table></div>
                <p class="small text-secondary p-3 mb-0">Source: {{ $o->evidence['source']['dataset'] ?? 'stored snapshot' }}@if($o->evidence['source']['gsc_fetch_run_id'] ?? null), Search Console snapshot #{{ $o->evidence['source']['gsc_fetch_run_id'] }}@endif @if($o->evidence['source']['property'] ?? null)· {{ $o->evidence['source']['property'] }}@endif. Missing rows are shown as “—”, never as zero.</p>
            </x-card>

            @if(!empty($o->evidence['confirmed_pages']))
                <x-card class="mt-3" title="Pages confirmed for this query" subtitle="From collected Search Console query × page rows (current period)" flush>
                    <div class="table-scroll"><table class="table app-table"><thead><tr><th>Page</th><th class="num">Clicks</th><th class="num">Impressions</th><th class="num">Position</th></tr></thead><tbody>
                        @foreach($o->evidence['confirmed_pages'] as $cp)<tr><td class="url"><span class="truncate-url mono" style="max-width:480px" title="{{ $cp['page'] }}">{{ $cp['page'] }}</span></td><td class="num">{{ Format::num($cp['clicks']) }}</td><td class="num">{{ Format::num($cp['impressions']) }}</td><td class="num">{{ Format::num($cp['position'], 1) }}</td></tr>@endforeach
                    </tbody></table></div>
                </x-card>
            @endif
        </div>

        <div class="col-xl-4">
            <x-card title="Priority reasoning" :subtitle="'Score '.Format::num($o->priority_score, 1).' / 100'">
                <p class="mb-2">{{ $o->priority_reason }}</p>
                <p class="small text-secondary mb-0">Priority is calculated by fixed rules from impact, size of change, position and critical-URL status. AI never sets or changes it.</p>
            </x-card>

            <x-card class="mt-3" title="Task">
                @if($task)
                    @php([$st, $sl] = Format::taskState($task->review_status, $task->execution_status))
                    <p class="mb-1"><a href="{{ route('tasks.show', $task) }}" class="fw-semibold">{{ $task->task_uid }}</a> <x-badge :tone="$st">{{ $sl }}</x-badge></p>
                    <p class="small mb-0">{{ $task->title }}</p>
                    @if($o->status === 'covered')<p class="small text-secondary mt-2 mb-0">{{ $o->skip_reason }}</p>@endif
                @else
                    <p class="small">{{ $o->skip_reason ?: ($o->status === 'selected' ? 'Selected for a task; generation did not complete.' : 'No task has been drafted for this finding.') }}</p>
                    @if($o->generation_error)<x-alert type="warning" class="small">{{ $o->generation_error }}</x-alert>@endif
                    @if($canGenerate)
                        @can('fetchData', $o->client)
                            <form method="POST" action="{{ route('opportunities.generate', $o) }}">@csrf
                                <x-button icon="sparkles" loading="Asking Gemini…">Generate task draft</x-button>
                            </form>
                            <p class="form-text mt-2 mb-0">Sends only the verified numbers above to Gemini. Respects the per-cycle limit of 3 tasks and duplicate checks.</p>
                        @endcan
                    @endif
                @endif
                @if($relatedTasks->isNotEmpty())
                    <hr><div class="small fw-semibold mb-1">Earlier tasks for the same issue</div>
                    @foreach($relatedTasks as $rt)<div class="small"><a href="{{ route('tasks.show', $rt) }}">{{ $rt->task_uid }}</a> · {{ Format::taskState($rt->review_status, $rt->execution_status)[1] }}</div>@endforeach
                @endif
            </x-card>

            <x-card class="mt-3" title="Analysis">
                <dl class="kv" style="grid-template-columns:110px 1fr">
                    <dt>Run</dt><dd><a href="{{ route('analysis.show', $o->analysis_run_id) }}">#{{ $o->analysis_run_id }}</a></dd>
                    <dt>Rank</dt><dd>{{ $o->rank ?? '—' }}</dd>
                    <dt>Thresholds</dt><dd class="small">@foreach($o->evidence['thresholds'] ?? [] as $k => $v)<div>{{ \App\Services\Analysis\RuleSet::definitions()[$k]['label'] ?? $k }}: <strong>{{ is_array($v) ? count($v) : $v }}</strong></div>@endforeach</dd>
                </dl>
            </x-card>
        </div>
    </div>
</x-layouts.app>
