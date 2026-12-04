@php use App\Support\Format; @endphp
@php($filtered = collect($filters)->filter(fn ($v) => $v !== null && $v !== '')->isNotEmpty())
<x-layouts.app title="Activity Logs" active="logs">
    <x-page-header title="Activity Logs" subtitle="Sign-ins, client changes, Search Console fetches, analyses, Gemini generation, task decisions, settings and scheduler events. Secrets are never recorded." />
    <x-card flush>
        <form method="GET" class="filter-bar" aria-label="Filter activity logs">
            <label class="visually-hidden" for="q">Search</label>
            <input id="q" class="form-control" type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Search description or event…" maxlength="100">
            <label class="visually-hidden" for="ev">Event</label>
            <select id="ev" class="form-select" name="event" data-autosubmit>
                <option value="">All events</option>
                @foreach($groups as $k => $l)<option value="{{ $k }}" @selected(($filters['event'] ?? null) === $k)>{{ $l }}</option>@endforeach
            </select>
            <label class="visually-hidden" for="st">Status</label>
            <select id="st" class="form-select" name="status" data-autosubmit><option value="">Any status</option>@foreach(['success' => 'Success', 'failure' => 'Failure', 'info' => 'Info'] as $k => $l)<option value="{{ $k }}" @selected(($filters['status'] ?? null) === $k)>{{ $l }}</option>@endforeach</select>
            <label class="visually-hidden" for="c">Client</label>
            <select id="c" class="form-select" name="client" data-autosubmit><option value="">All clients</option>@foreach($clients as $c)<option value="{{ $c->id }}" @selected(($filters['client'] ?? null) == $c->id)>{{ $c->name }}</option>@endforeach</select>
            @if($users->isNotEmpty())
                <label class="visually-hidden" for="u">User</label>
                <select id="u" class="form-select" name="user" data-autosubmit><option value="">Any user</option>@foreach($users as $u)<option value="{{ $u->id }}" @selected(($filters['user'] ?? null) == $u->id)>{{ $u->name }}</option>@endforeach</select>
            @endif
            <label class="visually-hidden" for="f">From</label><input id="f" class="form-control" type="date" name="from" value="{{ $filters['from'] ?? '' }}" title="On or after">
            <label class="visually-hidden" for="t">Until</label><input id="t" class="form-control" type="date" name="to" value="{{ $filters['to'] ?? '' }}" title="On or before">
            <button class="btn btn-light-soft" type="submit">Apply</button>
            @if($filtered)<a class="btn btn-link" href="{{ route('logs.index') }}">Clear</a>@endif
        </form>
        @if($rows->isEmpty())
            <x-empty-state icon="scroll-text" :title="$filtered ? 'No log entries match these filters' : 'No activity yet'" :text="$filtered ? 'Clear a filter to see more.' : 'Events appear here as people and the scheduler work.'" />
        @else
            <div class="table-scroll"><table class="table app-table">
                <thead><tr><th>When</th><th>Event</th><th>Status</th><th>Description</th><th>Client</th><th>User</th><th>Details</th></tr></thead>
                <tbody>
                @foreach($rows as $r)
                    <tr>
                        <td class="text-nowrap">{{ Format::dateTime($r->created_at) }}</td>
                        <td><code class="small">{{ $r->event }}</code></td>
                        <td><x-badge :tone="['success' => 'success', 'failure' => 'danger', 'info' => 'neutral'][$r->status] ?? 'neutral'">{{ ucfirst($r->status) }}</x-badge></td>
                        <td class="small" style="max-width:360px">{{ $r->description }}</td>
                        <td>{{ $r->client?->name ?? '—' }}</td>
                        <td>{{ $r->user?->name ?? (str_starts_with($r->event, 'scheduler.') ? 'system' : '—') }}</td>
                        <td class="small">
                            @if($r->context)
                                <details><summary class="text-primary" style="cursor:pointer">Context</summary><pre class="small mb-0 mt-1" style="white-space:pre-wrap;max-width:320px">{{ json_encode($r->context, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre></details>
                            @else<span class="text-secondary">—</span>@endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            <div class="app-pagination"><span>Showing {{ $rows->firstItem() }}–{{ $rows->lastItem() }} of {{ number_format($rows->total()) }}</span>{{ $rows->links() }}</div>
        @endif
    </x-card>
</x-layouts.app>
