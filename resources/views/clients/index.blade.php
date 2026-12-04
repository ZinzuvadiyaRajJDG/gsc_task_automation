@php use App\Support\Format; @endphp
<x-layouts.app title="Clients" active="clients">
    <x-page-header title="Clients" subtitle="Manage the clients whose Search Console data is analysed.">
        @can('create', App\Models\Client::class)
            <x-slot:actions><x-button href="{{ route('clients.create') }}" icon="plus">Add client</x-button></x-slot:actions>
        @endcan
    </x-page-header>

    <x-card flush>
        <form method="GET" class="filter-bar" role="search" aria-label="Filter clients">
            <div class="search"><x-icon name="search" /><label class="visually-hidden" for="s">Search</label>
                <input id="s" class="form-control" type="search" name="search" value="{{ request('search') }}" placeholder="Search name, website or property"></div>
            <select class="form-select" name="status" aria-label="Client status" data-autosubmit>
                <option value="">All statuses</option>
                <option value="active" @selected(request('status') === 'active')>Active</option>
                <option value="inactive" @selected(request('status') === 'inactive')>Inactive</option>
            </select>
            <select class="form-select" name="connection" aria-label="GSC connection" data-autosubmit>
                <option value="">All connections</option>
                @foreach(['connected' => 'Connected', 'not_connected' => 'Not connected', 'error' => 'Error', 'revoked' => 'Access revoked'] as $k => $v)
                    <option value="{{ $k }}" @selected(request('connection') === $k)>{{ $v }}</option>
                @endforeach
            </select>
            <select class="form-select" name="automation" aria-label="Automation" data-autosubmit>
                <option value="">Any automation</option>
                <option value="on" @selected(request('automation') === 'on')>Automation on</option>
                <option value="off" @selected(request('automation') === 'off')>Automation off</option>
            </select>
            <button class="btn btn-light-soft" type="submit">Apply</button>
            @if(request()->hasAny(['search', 'status', 'connection', 'automation']))<a class="btn btn-link" href="{{ route('clients.index') }}">Clear</a>@endif
        </form>

        @if($clients->isEmpty())
            <x-empty-state icon="building-2" :title="request()->hasAny(['search','status','connection','automation']) ? 'No clients match these filters' : 'No clients yet'"
                :text="request()->hasAny(['search','status','connection','automation']) ? 'Try clearing a filter or searching for something else.' : (auth()->user()->isAdmin() ? 'Add your first client to begin collecting Search Console data.' : 'You have not been assigned to any client yet. Ask an administrator for access.')" />
        @else
            <div class="table-scroll">
                <table class="table app-table">
                    <thead><tr>
                        <x-sort-th col="id" label="ID" :sort="$sort" :dir="$dir" />
                        <x-sort-th col="name" label="Client" :sort="$sort" :dir="$dir" />
                        <th scope="col">GSC property</th><th scope="col">Connection</th><th scope="col">Status</th><th scope="col">Automation</th>
                        <x-sort-th col="created_at" label="Created" :sort="$sort" :dir="$dir" />
                        <x-sort-th col="last_data_fetch_at" label="Last fetch" :sort="$sort" :dir="$dir" />
                        <x-sort-th col="last_analysis_at" label="Last analysis" :sort="$sort" :dir="$dir" />
                        <th scope="col"><span class="visually-hidden">Actions</span></th>
                    </tr></thead>
                    <tbody>
                    @foreach($clients as $c)
                        @php([$ct, $cl] = Format::gscStatus($c->gscStatus()))
                        @php([$st, $sl] = Format::clientStatus($c->status))
                        <tr>
                            <td class="text-secondary">#{{ $c->id }}</td>
                            <td><a class="cell-title" href="{{ route('clients.show', $c) }}">{{ $c->name }}</a><div class="cell-sub">{{ $c->website_url }}</div></td>
                            <td class="mono">{{ $c->gsc_property ?? '—' }}</td>
                            <td><x-badge :tone="$ct">{{ $cl }}</x-badge></td>
                            <td><x-badge :tone="$st">{{ $sl }}</x-badge></td>
                            <td><x-badge :tone="$c->automation_enabled ? 'primary' : 'neutral'">{{ $c->automation_enabled ? 'On' : 'Off' }}</x-badge></td>
                            <td>{{ Format::date($c->created_at) }}</td>
                            <td title="{{ Format::dateTime($c->last_data_fetch_at) }}">{{ $c->last_data_fetch_at ? Format::ago($c->last_data_fetch_at) : '—' }}</td>
                            <td title="{{ Format::dateTime($c->last_analysis_at) }}">{{ $c->last_analysis_at ? Format::ago($c->last_analysis_at) : '—' }}</td>
                            <td class="text-end text-nowrap">
                                <a class="btn btn-light-soft btn-sm btn-icon" href="{{ route('clients.show', $c) }}" aria-label="View {{ $c->name }}" title="View"><x-icon name="eye" /></a>
                                @can('update', $c)<a class="btn btn-light-soft btn-sm btn-icon" href="{{ route('clients.edit', $c) }}" aria-label="Edit {{ $c->name }}" title="Edit"><x-icon name="pencil" /></a>@endcan
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            <div class="app-pagination">
                <span>Showing {{ $clients->firstItem() }}–{{ $clients->lastItem() }} of {{ $clients->total() }}</span>
                {{ $clients->links() }}
            </div>
        @endif
    </x-card>
</x-layouts.app>
