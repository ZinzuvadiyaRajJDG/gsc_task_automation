@php use App\Support\Format; @endphp
@php($tz = $s->timezone)
@php($fmt = fn ($d) => $d ? $d->copy()->setTimezone($tz)->format('D j M Y, H:i') : '—')
@php($tone = ['healthy' => 'success', 'stale' => 'danger', 'unknown' => 'warning'][$health['state']])
<x-layouts.app title="Automation" active="settings.automation">
    <x-page-header title="Settings" subtitle="Weekly automation, scheduler health and retry behaviour." />
    @include('settings._tabs', ['current' => 'settings.automation'])

    <div class="row g-3 mb-3">
        <div class="col-6 col-lg-3"><x-card class="h-100"><div class="cell-sub">Weekly automation</div><div class="fs-5 fw-semibold mt-1"><x-badge :tone="$s->enabled ? 'success' : 'neutral'">{{ $s->enabled ? 'On' : 'Off' }}</x-badge></div><div class="cell-sub mt-1">{{ ucfirst($s->run_day) }} {{ $s->run_time }} · {{ $s->timezone }}</div></x-card></div>
        <div class="col-6 col-lg-3"><x-card class="h-100"><div class="cell-sub">Next run</div><div class="fw-semibold mt-1">{{ $s->enabled ? $fmt($next) : 'Not scheduled' }}</div><div class="cell-sub mt-1">{{ $s->enabled ? $nextPeriods->currentStart.' → '.$nextPeriods->currentEnd.' vs '.$nextPeriods->previousStart.' → '.$nextPeriods->previousEnd : 'Switched off' }}</div></x-card></div>
        <div class="col-6 col-lg-3"><x-card class="h-100"><div class="cell-sub">Scheduler (cron) health</div><div class="mt-1"><x-badge :tone="$tone">{{ $health['label'] }}</x-badge></div><div class="cell-sub mt-1">{{ $health['detail'] }}</div></x-card></div>
        <div class="col-6 col-lg-3"><x-card class="h-100"><div class="cell-sub">Last runs</div>
            <dl class="kv mt-1 mb-0" style="grid-template-columns:90px 1fr">
                <dt>Scheduled</dt><dd>{{ $fmt($s->last_scheduled_at) }}</dd>
                <dt>Successful</dt><dd>{{ $fmt($s->last_success_at) }}</dd>
                <dt>Failed</dt><dd>{{ $fmt($s->last_failure_at) }}</dd>
            </dl></x-card></div>
    </div>

    <div class="row g-3">
        <div class="col-lg-7">
            <x-card title="Schedule and behaviour">
                <form method="POST" action="{{ route('settings.automation.update') }}">
                    @csrf @method('PUT')
                    <div class="row">
                        <div class="col-md-6"><x-field name="enabled" label="Weekly automation" :options="['1' => 'On', '0' => 'Off']" :value="$s->enabled ? '1' : '0'" help="Global switch. Clients are also switched on individually below." /></div>
                        <div class="col-md-6"><x-field name="comparison_method" label="Comparison method" :options="config('automation.methods')" :value="$s->comparison_method" help="Applied to every client so results are comparable across the pilot." /></div>
                        <div class="col-md-4"><x-field name="run_day" label="Run day" :options="collect(config('automation.days'))->mapWithKeys(fn ($d) => [$d => ucfirst($d)])->all()" :value="$s->run_day" /></div>
                        <div class="col-md-4"><x-field name="run_time" label="Run time (24h)" :value="$s->run_time" placeholder="09:00" required /></div>
                        <div class="col-md-4"><x-field name="timezone" label="Timezone" :options="array_combine($timezones, $timezones)" :value="$s->timezone" required help="Scheduling only. Search Console dates use Pacific Time." /></div>
                        <div class="col-md-4"><x-field name="task_cap" label="Tasks per client per run" type="number" min="1" :max="config('analysis.hard_task_cap')" :value="$s->task_cap" required help="Never above {{ config('analysis.hard_task_cap') }}." /></div>
                        <div class="col-md-4"><x-field name="retry_enabled" label="Automatic retry" :options="['1' => 'On', '0' => 'Off']" :value="$s->retry_enabled ? '1' : '0'" /></div>
                        <div class="col-md-2"><x-field name="retry_attempts" label="Attempts" type="number" min="1" max="3" :value="$s->retry_attempts" required /></div>
                        <div class="col-md-2"><x-field name="retry_interval_minutes" label="Interval (min)" type="number" min="5" max="1440" :value="$s->retry_interval_minutes" required /></div>
                    </div>
                    <p class="form-text">Retries apply to temporary problems only (rate limits, Google or Gemini outages, timeouts, interrupted runs) and double the wait each time. Revoked credentials, permission errors and an invalid or unavailable Gemini setup are never retried automatically.
                        Turning automation on (or moving the schedule) never fires a time that has already passed — use <em>Run now</em> for that.</p>
                    <x-button icon="save" loading="Saving…">Save settings</x-button>
                </form>
            </x-card>
        </div>
        <div class="col-lg-5">
            <x-card title="Actions">
                <div class="d-flex flex-wrap gap-2">
                    <form method="POST" action="{{ route('settings.automation.run-now') }}" data-confirm="Run the weekly analysis now for every client with automation on? It uses the latest scheduled periods; periods that already have a cycle are never run twice." data-confirm-title="Run now" data-confirm-button="Run now">
                        @csrf <x-button icon="play" loading="Running…">Run Now</x-button>
                    </form>
                    <form method="POST" action="{{ route('settings.automation.test') }}">
                        @csrf <x-button variant="light-soft" icon="timer" loading="Testing…">Test Scheduler</x-button>
                    </form>
                    <x-button variant="light-soft" icon="scroll-text" href="{{ route('logs.index', ['event' => 'scheduler']) }}">View Logs</x-button>
                </div>
                <p class="form-text mt-2 mb-0"><strong>Run Now</strong> works for a short time in this request; unfinished work continues on the next cron tick. <strong>Test Scheduler</strong> only proves the tick code runs — it is not counted as cron evidence.</p>
            </x-card>
            <x-card title="cPanel cron job" class="mt-3">
                <p class="small mb-2">Add one cron job (cPanel → Cron Jobs). Use the PHP 8.3 CLI path your host shows; this is a template, confirm the path with the host:</p>
                <div class="d-flex gap-2 align-items-start"><code class="small text-break flex-grow-1">*/{{ $interval }} * * * * {{ $cronCommand }}</code>
                    <button type="button" class="btn btn-light-soft btn-sm" data-copy="*/{{ $interval }} * * * * {{ $cronCommand }}" aria-label="Copy cron command"><x-icon name="copy" /></button></div>
                <p class="form-text mt-2 mb-0">Expected frequency here: every {{ $interval }} minutes (<code>AUTOMATION_CRON_INTERVAL_MINUTES</code>). The weekly run starts on the first tick at or after the scheduled time, so it can start up to {{ $interval }} minutes late. Health turns <em>Healthy</em> only when a real cron tick was recorded within {{ $interval * 3 }} minutes.</p>
            </x-card>
        </div>
    </div>

    <x-card title="Clients" subtitle="Per-client switch. A client runs only if it is active, switched on here and has a working Search Console connection." class="mt-3" flush>
        <div class="table-scroll"><table class="table app-table">
            <thead><tr><th>Client</th><th>GSC</th><th>Automation</th><th>Latest scheduled cycle</th><th></th></tr></thead>
            <tbody>
            @forelse($clients as $c)
                @php($cy = $latest[$c->id] ?? null)
                @php([$gt, $gl] = Format::gscStatus($c->gscStatus()))
                <tr>
                    <td><a class="cell-title" href="{{ route('clients.show', $c) }}">{{ $c->name }}</a></td>
                    <td><x-badge :tone="$gt">{{ $gl }}</x-badge></td>
                    <td><x-badge :tone="$c->automation_enabled ? 'primary' : 'neutral'">{{ $c->automation_enabled ? 'On' : 'Off' }}</x-badge></td>
                    <td>@if($cy)<span class="text-nowrap">{{ $cy->current_start->format('d M') }} – {{ $cy->current_end->format('d M Y') }}</span> <x-badge :tone="['completed' => 'success', 'failed' => 'danger', 'partial' => 'warning', 'skipped' => 'neutral'][$cy->status] ?? 'primary'">{{ $cy->label() }}</x-badge>@else<span class="text-secondary">None yet</span>@endif</td>
                    <td class="text-end">
                        <form method="POST" action="{{ route('clients.automation', $c) }}" class="d-inline" data-confirm="{{ $c->automation_enabled ? 'Turn weekly automation off for this client?' : 'Turn weekly automation on for this client?' }}" data-confirm-title="Automation" data-confirm-button="{{ $c->automation_enabled ? 'Turn off' : 'Turn on' }}">
                            @csrf @method('PATCH')<x-button variant="light-soft" size="sm" icon="zap">{{ $c->automation_enabled ? 'Turn off' : 'Turn on' }}</x-button>
                        </form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="5"><x-empty-state icon="building-2" title="No active clients" text="Add a client and connect Search Console first." /></td></tr>
            @endforelse
            </tbody>
        </table></div>
    </x-card>

    <x-card title="Recent scheduled cycles" subtitle="One row per client and intended pair of periods; repeating a run never creates a second row." class="mt-3" flush>
        @if($cycles->isEmpty())
            <x-empty-state icon="history" title="No scheduled cycles yet" text="They appear here when the weekly run (or Run Now) happens." />
        @else
            <div class="table-scroll"><table class="table app-table">
                <thead><tr><th>Cycle</th><th>Client</th><th>Periods</th><th>Status</th><th class="num">Attempts</th><th>Details</th><th></th></tr></thead>
                <tbody>
                @foreach($cycles as $cy)
                    <tr>
                        <td>#{{ $cy->id }}<div class="cell-sub">{{ $cy->source }}</div></td>
                        <td><span class="truncate-url" style="max-width:150px">{{ $cy->client->name }}</span></td>
                        <td class="text-nowrap">{{ $cy->current_start->format('d M') }} – {{ $cy->current_end->format('d M Y') }}<div class="cell-sub">vs {{ $cy->previous_start->format('d M') }} – {{ $cy->previous_end->format('d M') }}</div></td>
                        <td><x-badge :tone="['completed' => 'success', 'failed' => 'danger', 'partial' => 'warning', 'skipped' => 'neutral', 'waiting_for_data' => 'warning', 'retry_wait' => 'warning'][$cy->status] ?? 'primary'">{{ $cy->label() }}</x-badge>
                            @if($cy->next_attempt_at && in_array($cy->status, ['waiting_for_data', 'retry_wait']))<div class="cell-sub">next check {{ $fmt($cy->next_attempt_at) }}</div>@endif</td>
                        <td class="num">{{ $cy->attempts }}</td>
                        <td class="small" style="max-width:340px">{{ \Illuminate\Support\Str::limit($cy->reason ?? '', 140) ?: '—' }}
                            @if($cy->analysisRun)<div><a href="{{ route('analysis.show', $cy->analysisRun) }}">Analysis #{{ $cy->analysisRun->id }}</a></div>@endif</td>
                        <td class="text-end">
                            @if(in_array($cy->status, ['failed', 'partial', 'waiting_for_data', 'retry_wait', 'skipped']))
                                <form method="POST" action="{{ route('settings.automation.retry', $cy) }}" data-confirm="Retry this cycle now for the same periods? Existing data and tasks are kept and never duplicated." data-confirm-title="Retry cycle" data-confirm-button="Retry">
                                    @csrf <x-button variant="light-soft" size="sm" icon="rotate-ccw">Retry</x-button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            <div class="app-pagination"><span>Showing {{ $cycles->firstItem() }}–{{ $cycles->lastItem() }} of {{ number_format($cycles->total()) }}</span>{{ $cycles->links() }}</div>
        @endif
    </x-card>
</x-layouts.app>
