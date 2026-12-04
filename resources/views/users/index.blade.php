@php use App\Support\Format; @endphp
<x-layouts.app title="User Management" active="settings.users">
    <x-page-header title="Settings" subtitle="User management.">
        <x-slot:actions><x-button href="{{ route('users.create') }}" icon="user-plus">Add user</x-button></x-slot:actions>
    </x-page-header>
    @include('settings._tabs', ['current' => 'settings.users'])
    <x-card flush>
        <form method="GET" class="filter-bar" role="search" aria-label="Filter users">
            <div class="search"><x-icon name="search" /><label class="visually-hidden" for="us">Search users</label><input id="us" class="form-control" type="search" name="search" value="{{ request('search') }}" placeholder="Search name or email"></div>
            <select class="form-select" name="role" aria-label="Role" data-autosubmit><option value="">All roles</option><option value="admin" @selected(request('role')==='admin')>Administrator</option><option value="member" @selected(request('role')==='member')>SEO team member</option></select>
            <select class="form-select" name="active" aria-label="Status" data-autosubmit><option value="">All statuses</option><option value="1" @selected(request('active')==='1')>Active</option><option value="0" @selected(request('active')==='0')>Deactivated</option></select>
            <button class="btn btn-light-soft" type="submit">Apply</button>
        </form>
        @if($users->isEmpty())
            <x-empty-state icon="users" title="No users match" text="Adjust the filters." />
        @else
        <div class="table-scroll"><table class="table app-table">
            <thead><tr><th>User</th><th>Role</th><th>Status</th><th>Clients</th><th>Last sign-in</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody>
            @foreach($users as $u)
                <tr>
                    <td><span class="cell-title">{{ $u->name }}</span> @if($u->id === auth()->id())<x-badge tone="primary">You</x-badge>@endif<div class="cell-sub">{{ $u->email }}</div></td>
                    <td>{{ $u->isAdmin() ? 'Administrator' : 'SEO team member' }}</td>
                    <td><x-badge :tone="$u->is_active ? 'success' : 'neutral'">{{ $u->is_active ? 'Active' : 'Deactivated' }}</x-badge></td>
                    <td>{{ $u->isAdmin() ? 'All' : $u->clients_count }}</td>
                    <td>{{ $u->last_login_at ? Format::ago($u->last_login_at) : 'Never' }}</td>
                    <td class="text-end text-nowrap">
                        <a class="btn btn-light-soft btn-sm btn-icon" href="{{ route('users.edit', $u) }}" aria-label="Edit {{ $u->name }}" title="Edit"><x-icon name="pencil" /></a>
                        @if($u->id !== auth()->id())
                        <form class="d-inline" method="POST" action="{{ route('users.active', $u) }}" data-confirm="{{ $u->is_active ? 'Deactivate '.$u->name.'? They are signed out and cannot sign in until reactivated.' : 'Reactivate '.$u->name.'?' }}" data-confirm-title="{{ $u->is_active ? 'Deactivate user' : 'Activate user' }}" data-confirm-button="{{ $u->is_active ? 'Deactivate' : 'Activate' }}" data-confirm-variant="{{ $u->is_active ? 'danger' : 'primary' }}">
                            @csrf @method('PATCH')<button class="btn btn-sm {{ $u->is_active ? 'btn-soft-danger' : 'btn-light-soft' }} btn-icon" type="submit" aria-label="{{ $u->is_active ? 'Deactivate' : 'Activate' }} {{ $u->name }}" title="{{ $u->is_active ? 'Deactivate' : 'Activate' }}"><x-icon name="power" /></button></form>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody></table></div>
        <div class="app-pagination"><span>{{ $users->total() }} {{ Str::plural('user', $users->total()) }}</span>{{ $users->links() }}</div>
        @endif
    </x-card>
</x-layouts.app>
