@php use App\Support\Format; @endphp
@php($filtered = collect($filters)->except(['sort', 'dir'])->filter(fn ($v) => $v !== null && $v !== '')->isNotEmpty())
<x-layouts.app title="Tasks" active="tasks.index">
    <x-page-header title="Tasks" subtitle="AI-drafted SEO tasks. Nothing is approved until a person reviews it." />

    <div class="row g-3">
        @foreach([['total', 'Total tasks', 'primary', ''], ['pending', 'Pending review', 'warning', 'pending'], ['approved', 'Approved', 'success', 'approved'], ['in_progress', 'In progress', 'primary', 'in_progress'], ['completed', 'Completed', 'success', 'completed'], ['rejected', 'Rejected', 'danger', 'rejected']] as [$k, $l, $tone, $state])
            <div class="col-6 col-md-4 col-xl-2"><a class="text-decoration-none" href="{{ request()->fullUrlWithQuery(['state' => $state ?: null, 'page' => null]) }}"><div class="app-card kpi-card" style="--kpi-color:var(--app-{{ $tone }})"><div class="kpi-label">{{ $l }}</div><div class="kpi-value">{{ Format::num($summary[$k]) }}</div></div></a></div>
        @endforeach
    </div>

    <x-card class="mt-3" flush>
        <form method="GET" class="filter-bar" role="search" aria-label="Filter tasks">
            <div class="search"><x-icon name="search" /><label class="visually-hidden" for="s">Search tasks</label><input id="s" class="form-control" type="search" name="search" value="{{ $filters['search'] ?? '' }}" placeholder="Search title, URL, query or ID"></div>
            <label class="visually-hidden" for="c">Client</label><select id="c" class="form-select" name="client" data-autosubmit><option value="">All clients</option>@foreach($clients as $c)<option value="{{ $c->id }}" @selected(($filters['client'] ?? null) == $c->id)>{{ $c->name }}</option>@endforeach</select>
            <label class="visually-hidden" for="st">State</label><select id="st" class="form-select" name="state" data-autosubmit><option value="">Any state</option>@foreach($states as $k => $l)<option value="{{ $k }}" @selected(($filters['state'] ?? null) === $k)>{{ $l }}</option>@endforeach</select>
            <label class="visually-hidden" for="p">Priority</label><select id="p" class="form-select" name="priority" data-autosubmit><option value="">Any priority</option>@foreach(['high' => 'High', 'medium' => 'Medium', 'low' => 'Low'] as $k => $l)<option value="{{ $k }}" @selected(($filters['priority'] ?? null) === $k)>{{ $l }}</option>@endforeach</select>
            <label class="visually-hidden" for="ty">Category</label><select id="ty" class="form-select" name="type" data-autosubmit><option value="">All categories</option>@foreach($categories as $k => $l)<option value="{{ $k }}" @selected(($filters['type'] ?? null) === $k)>{{ $l }}</option>@endforeach</select>
            <label class="visually-hidden" for="as">Assignee</label><select id="as" class="form-select" name="assignee" data-autosubmit><option value="">Any assignee</option><option value="me" @selected(($filters['assignee'] ?? null) === 'me')>Assigned to me</option><option value="none" @selected(($filters['assignee'] ?? null) === 'none')>Unassigned</option>@foreach($assignees as $u)<option value="{{ $u->id }}" @selected(($filters['assignee'] ?? null) == $u->id)>{{ $u->name }}</option>@endforeach</select>
            <input type="hidden" name="sort" value="{{ $sort }}"><input type="hidden" name="dir" value="{{ $dir }}">
            <button class="btn btn-light-soft" type="submit">Apply</button>
            @if($filtered)<a class="btn btn-link" href="{{ route('tasks.index') }}">Clear</a>@endif
        </form>
        @if($rows->isEmpty())
            <x-empty-state icon="list-checks" :title="$filtered ? 'No tasks match these filters' : 'No tasks yet'" :text="$filtered ? 'Clear a filter to see more.' : 'Tasks appear after an analysis finds opportunities and Gemini drafts them. An analysis with no tasks is a valid result.'">
                @unless($filtered)<x-button href="{{ route('analysis.create') }}" icon="play">Run analysis</x-button>@endunless
            </x-empty-state>
        @else
            <div class="table-scroll"><table class="table app-table">
                <thead><tr><x-sort-th col="task" label="Task" :sort="$sort" :dir="$dir" /><x-sort-th col="title" label="Title" :sort="$sort" :dir="$dir" /><th>Client</th><x-sort-th col="type" label="Category" :sort="$sort" :dir="$dir" /><x-sort-th col="priority" label="Priority" :sort="$sort" :dir="$dir" /><x-sort-th col="state" label="State" :sort="$sort" :dir="$dir" /><th>Assignee</th><x-sort-th col="generated" label="Drafted" :sort="$sort" :dir="$dir" />@if(auth()->user()->isAdmin())<th><span class="visually-hidden">Actions</span></th>@endif</tr></thead>
                <tbody>
                @foreach($rows as $t)
                    @php([$pt, $pl] = Format::priority($t->priority)) @php([$tt, $tl] = Format::taskState($t->review_status, $t->execution_status))
                    <tr>
                        <td class="text-nowrap"><a class="cell-title" href="{{ route('tasks.show', $t) }}">{{ $t->task_uid }}</a></td>
                        <td style="min-width:260px;max-width:420px"><a href="{{ route('tasks.show', $t) }}" class="text-body">{{ $t->title }}</a><div class="cell-sub"><span class="truncate-url" style="max-width:380px" title="{{ $t->url ?? $t->query }}">{{ $t->url ?? $t->query }}</span></div></td>
                        <td><span class="truncate-url" style="max-width:150px" title="{{ $t->client->name }}">{{ $t->client->name }}</span></td>
                        <td>{{ Format::typeShort($t->type) }}</td>
                        <td><x-badge :tone="$pt">{{ $pl }}</x-badge></td>
                        <td><x-badge :tone="$tt">{{ $tl }}</x-badge></td>
                        <td>{{ $t->assignee?->name ?? '—' }}</td>
                        <td class="text-nowrap">{{ Format::date($t->generated_at ?? $t->created_at) }}</td>
                        @if(auth()->user()->isAdmin())
                            <td class="text-end"><form method="POST" action="{{ route('tasks.destroy', $t) }}" class="d-inline" data-confirm="Delete task {{ $t->task_uid }} permanently? Its review history and activity are deleted too." data-confirm-title="Delete task" data-confirm-button="Delete task" data-confirm-variant="danger">@csrf @method('DELETE')
                                <button class="btn btn-sm btn-light-soft text-danger" title="Delete task {{ $t->task_uid }}"><x-icon name="trash-2" label="Delete task {{ $t->task_uid }}" /></button></form></td>
                        @endif
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            <div class="app-pagination"><span>Showing {{ $rows->firstItem() }}–{{ $rows->lastItem() }} of {{ number_format($rows->total()) }}</span>{{ $rows->links() }}</div>
        @endif
    </x-card>
</x-layouts.app>
