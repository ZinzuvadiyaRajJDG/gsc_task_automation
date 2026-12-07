@php use App\Support\Format; @endphp
@php
    [$pt, $pl] = Format::priority($t->priority); [$tt, $tl] = Format::taskState($t->review_status, $t->execution_status);
    $m = $t->metrics ?? []; $c = $m['current'] ?? []; $p = $m['previous'] ?? []; $ch = $m['changes'] ?? [];
    $rows = [['Clicks', 'clicks', 0], ['Impressions', 'impressions', 0], ['CTR (%)', 'ctr_pct', 2], ['Average position', 'position', 1]];
    $orig = $t->original_ai_content ?? [];
    $changedFromAi = $t->review_status === 'edited' || $t->reviews->contains('decision', 'edited');
    $plain = collect([
        $t->task_uid.' · '.$t->title, 'Client: '.$t->client->name, 'Priority: '.$pl.' · '.Format::typeLabel($t->type),
        $t->url ? 'Page: '.$t->url : null, $t->query ? 'Query: '.$t->query : null,
        'Periods: '.Format::date($t->current_start).' – '.Format::date($t->current_end).' vs '.Format::date($t->previous_start).' – '.Format::date($t->previous_end),
        '', 'Finding: '.$t->finding, '', 'Why it may matter: '.$t->explanation, '', 'Proposed actions:', ...collect($t->proposed_actions ?? [])->map(fn ($a, $i) => ($i + 1).'. '.$a)->all(),
        '', 'How to verify: '.$t->verification_method, $t->data_gaps ? '' : null, $t->data_gaps ? 'Data gaps: '.$t->data_gaps : null, '', 'Link: '.$protectedLink,
    ])->filter(fn ($l) => $l !== null)->implode("\n");
@endphp
<x-layouts.app title="{{ $t->task_uid }}" active="tasks.index">
    <x-page-header :title="$t->task_uid" :subtitle="$t->title">
        <x-slot:actions>
            <x-button variant="light-soft" href="{{ route('tasks.index') }}" icon="arrow-left">All tasks</x-button>
            <button type="button" class="btn btn-light-soft" data-copy="{{ $plain }}"><x-icon name="copy" /> Copy details</button>
            <button type="button" class="btn btn-light-soft" data-copy="{{ $protectedLink }}"><x-icon name="link" /> Copy link</button>
        </x-slot:actions>
    </x-page-header>
    @if($errors->any())<x-alert type="danger"><ul class="mb-0">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></x-alert>@endif
    @if($t->edit_request && $t->review_status !== 'rejected' && $t->execution_status === 'not_started')<x-alert type="warning"><strong>Changes requested:</strong> {{ $t->edit_request }}</x-alert>@endif

    <div class="row g-3">
        <div class="col-xl-8">
            <x-card title="Overview">
                <x-slot:actions><x-badge :tone="$pt">{{ $pl }} priority</x-badge><x-badge :tone="$tt">{{ $tl }}</x-badge></x-slot:actions>
                <dl class="kv mb-0">
                    <dt>Client</dt><dd>{{ $t->client->name }}</dd>
                    <dt>Category</dt><dd>{{ Format::typeLabel($t->type) }}</dd>
                    @if($t->url)<dt>Page</dt><dd class="mono">{{ $t->url }}</dd>@endif
                    @if($t->query)<dt>Query</dt><dd>{{ $t->query }}</dd>@endif
                    <dt>Periods</dt><dd>{{ Format::date($t->current_start) }} – {{ Format::date($t->current_end) }} <span class="text-secondary">vs</span> {{ Format::date($t->previous_start) }} – {{ Format::date($t->previous_end) }}</dd>
                    <dt>Drafted</dt><dd>{{ Format::dateTime($t->generated_at) }} @if($orig['ai_request_log_id'] ?? null)by AI (Gemini) from verified Search Console data @else — no AI request is recorded for this task @endif @if($run) · <a href="{{ route('analysis.show', $run) }}">Analysis #{{ $run->id }}</a>@endif @if($t->opportunity)· <a href="{{ route('opportunities.show', $t->opportunity) }}">Opportunity</a>@endif</dd>
                </dl>
            </x-card>

            <x-card class="mt-3" title="Evidence" subtitle="Numbers come from stored Search Console data, not from AI" flush>
                @if($c || $p)
                    <div class="table-scroll"><table class="table app-table"><thead><tr><th>Metric</th><th class="num">Previous</th><th class="num">Current</th><th class="num">Change</th></tr></thead><tbody>
                        @foreach($rows as [$l, $k, $d])<tr><td>{{ $l }}</td><td class="num">{{ Format::num($p[$k] ?? null, $d) }}</td><td class="num">{{ Format::num($c[$k] ?? null, $d) }}</td>
                            <td class="num">@if($k === 'ctr_pct')<x-delta :value="$ch['ctr_pp'] ?? null" suffix=" pp" :decimals="2" />@elseif($k === 'position')<x-delta :value="$ch['position_change'] ?? null" suffix="" :decimals="1" :lower-is-better="true" />@else<x-delta :value="$ch[$k.'_pct'] ?? null" />@endif</td></tr>@endforeach
                    </tbody></table></div>
                @endif
                <p class="small p-3 mb-0">{{ $m['detection_reason'] ?? '' }}<br><span class="text-secondary">{{ $m['priority_reason'] ?? '' }}</span></p>
                @if(!empty($m['confirmed_pages']))<div class="px-3 pb-3 small"><strong>Pages confirmed by Search Console for this query:</strong><ul class="mb-0">@foreach($m['confirmed_pages'] as $cp)<li class="mono" style="word-break:break-all">{{ $cp['page'] }} <span class="text-secondary">({{ $cp['clicks'] }} clicks)</span></li>@endforeach</ul></div>@endif
            </x-card>

            <x-card class="mt-3" title="Analysis" :subtitle="$changedFromAi ? 'Edited by a reviewer - the original AI draft is kept below' : 'AI draft'">
                @if($editable)
                    @can('review', $t)
                    <form method="POST" action="{{ route('tasks.update', $t) }}" id="editForm">@csrf @method('PUT')
                        <x-field name="title" label="Title" :value="$t->title" required />
                        <x-field name="finding" label="Finding" type="textarea" rows="3" :value="$t->finding" required />
                        <x-field name="explanation" label="Why it may matter" type="textarea" rows="3" :value="$t->explanation" required />
                        <x-field name="proposed_actions" label="Proposed actions (one per line)" type="textarea" rows="6" :value="implode(PHP_EOL, $t->proposed_actions ?? [])" required help="Between 1 and 8 actions." />
                        <x-field name="verification_method" label="How to verify" type="textarea" rows="3" :value="$t->verification_method" required />
                        <x-field name="comment" label="Edit note (optional)" :value="''" />
                        <x-button icon="save" loading="Saving…">Save edits</x-button>
                        <span class="small text-secondary ms-2">Saving marks the task Edited; it still needs approval.</span>
                    </form>
                    @endcan
                @else
                    <h3 class="h6">Finding</h3><p>{{ $t->finding }}</p>
                    <h3 class="h6">Why it may matter</h3><p>{{ $t->explanation }}</p>
                    <h3 class="h6">Proposed actions</h3><ol>@foreach($t->proposed_actions ?? [] as $a)<li>{{ $a }}</li>@endforeach</ol>
                    <h3 class="h6">How to verify</h3><p class="mb-0">{{ $t->verification_method }}</p>
                @endif
                @if($t->data_gaps)<x-alert type="warning" class="mt-3 mb-0 small"><strong>Data gaps:</strong> {!! nl2br(e($t->data_gaps)) !!}</x-alert>@endif
                @if($changedFromAi && $orig)
                    <details class="mt-3"><summary class="small fw-semibold" style="cursor:pointer">Original AI draft (preserved)</summary>
                        <div class="small mt-2"><strong>{{ $orig['task_title'] ?? '' }}</strong><p class="mb-1 mt-1">{{ $orig['finding'] ?? '' }}</p><p class="mb-1">{{ $orig['opportunity_explanation'] ?? '' }}</p><ol class="mb-1">@foreach($orig['proposed_actions'] ?? [] as $a)<li>{{ $a }}</li>@endforeach</ol><p class="mb-0">{{ $orig['verification_method'] ?? '' }}</p></div></details>
                @endif
            </x-card>
        </div>

        <div class="col-xl-4">
            <x-card title="Review and execution">
                <p class="small text-secondary">Only people can approve. AI drafts are never approved automatically.</p>
                @can('review', $t)
                    @forelse($actions as $key => $label)
                        @if(in_array($key, ['accept', 'approve', 'start', 'complete', 'reopen']))
                            <form method="POST" action="{{ route('tasks.transition', $t) }}" class="mb-2" @if(in_array($key, ['complete', 'reopen'])) data-confirm="{{ $key === 'complete' ? 'Mark this task as completed?' : 'Reopen this task?' }}" data-confirm-button="{{ $label }}" @endif>@csrf
                                <input type="hidden" name="action" value="{{ $key }}">
                                <x-button :variant="in_array($key, ['accept', 'approve']) ? 'success' : ($key === 'reopen' ? 'light-soft' : 'primary')" icon="{{ $key === 'reopen' ? 'rotate-ccw' : 'check' }}" class="w-100">{{ $label }}</x-button>
                            </form>
                        @endif
                    @empty
                        <p class="small mb-2">No further actions: this task is {{ strtolower($tl) }}.</p>
                    @endforelse
                    @if(isset($actions['request_edits']) || isset($actions['reject']))
                        <hr>
                        <form method="POST" action="{{ route('tasks.transition', $t) }}" id="decisionForm">@csrf
                            <label class="form-label" for="comment">Comment <span class="text-secondary fw-normal">(required to reject or request changes)</span></label>
                            <textarea class="form-control mb-2" id="comment" name="comment" rows="3" maxlength="1000">{{ old('comment') }}</textarea>
                            <div class="d-flex flex-wrap gap-2">
                                @if(isset($actions['request_edits']))<button class="btn btn-light-soft" name="action" value="request_edits"><x-icon name="message-square" /> Request changes</button>@endif
                                @if(isset($actions['reject']))<button class="btn btn-danger" name="action" value="reject"><x-icon name="circle-x" /> Reject</button>@endif
                            </div>
                        </form>
                    @endif
                @endcan
                <hr>
                @can('assign', $t)
                    <form method="POST" action="{{ route('tasks.assign', $t) }}">@csrf @method('PATCH')
                        <label class="form-label" for="assigned_to">Assignee</label>
                        <div class="d-flex gap-2"><select class="form-select" id="assigned_to" name="assigned_to"><option value="">Unassigned</option>@foreach($assignable as $u)<option value="{{ $u->id }}" @selected($t->assigned_to === $u->id)>{{ $u->name }}</option>@endforeach</select><x-button variant="light-soft">Save</x-button></div>
                    </form>
                @endcan
                @can('delete', $t)
                    <hr>
                    <form method="POST" action="{{ route('tasks.destroy', $t) }}" data-confirm="Delete task {{ $t->task_uid }} permanently? Its review history and activity are deleted too. The finding it came from goes back to Detected, so a new task can be generated later." data-confirm-title="Delete task" data-confirm-button="Delete task" data-confirm-variant="danger">@csrf @method('DELETE')
                        <x-button variant="outline-danger" icon="trash-2" class="w-100">Delete task</x-button>
                    </form>
                    <p class="small text-secondary mt-1 mb-0">Administrators only. This cannot be undone.</p>
                @endcan
                @if($t->approved_at)<p class="small text-secondary mt-3 mb-0">Approved {{ Format::dateTime($t->approved_at) }}@if($t->approved_by) by {{ \App\Models\User::find($t->approved_by)?->name }}@endif.@if($t->started_at) Started {{ Format::dateTime($t->started_at) }}.@endif @if($t->completed_at) Completed {{ Format::dateTime($t->completed_at) }}.@endif</p>@endif
            </x-card>

            <x-card class="mt-3" title="Review history">
                @if($t->reviews->isEmpty())<p class="small text-secondary mb-0">No human review yet.</p>
                @else<ul class="list-unstyled small mb-0">@foreach($t->reviews->sortByDesc('id') as $r)<li class="mb-2"><x-badge :tone="Format::reviewStatus($r->decision)[0]">{{ Format::reviewStatus($r->decision)[1] }}</x-badge> {{ $r->reviewer?->name ?? 'Unknown' }} · {{ Format::dateTime($r->decided_at) }}@if($r->comments)<div class="text-secondary">{{ $r->comments }}</div>@endif</li>@endforeach</ul>@endif
            </x-card>

            <x-card class="mt-3" title="Activity">
                <ul class="timeline">@foreach($t->activity->sortByDesc('id') as $a)<li><span class="t-dot {{ in_array($a->event, ['reject']) ? 'danger' : (in_array($a->event, ['accept', 'approve', 'complete']) ? 'success' : '') }}"><x-icon name="circle-check" /></span><div class="t-title">{{ $a->description }}</div><div class="t-meta">{{ Format::dateTime($a->created_at) }} · {{ $a->user?->name ?? 'System' }}</div></li>@endforeach</ul>
            </x-card>
        </div>
    </div>
</x-layouts.app>
