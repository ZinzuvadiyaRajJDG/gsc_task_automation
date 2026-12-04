@php use App\Support\Format; @endphp
@php($conn = $client->gscConnection)
@php([$ct, $cl] = Format::gscStatus($client->gscStatus()))
@php([$st, $sl] = Format::clientStatus($client->status))
<x-layouts.app :title="$client->name" active="clients">
    <x-page-header :title="$client->name" :subtitle="$client->website_url">
        <x-slot:actions>
            <x-button variant="light-soft" href="{{ route('clients.index') }}" icon="chevron-left">All clients</x-button>
            @if($client->isActive() && $conn?->isConnected())
                <x-button variant="primary" href="{{ route('gsc.performance', ['client' => $client->id]) }}" icon="chart-line">View GSC performance</x-button>
            @endif
            @can('update', $client)<x-button variant="light-soft" href="{{ route('clients.edit', $client) }}" icon="pencil">Edit</x-button>@endcan
        </x-slot:actions>
    </x-page-header>

    <div class="row g-3">
        <div class="col-lg-5">
            <x-card title="Client details">
                <dl class="kv">
                    <dt>Client ID</dt><dd>#{{ $client->id }}</dd>
                    <dt>Status</dt><dd><x-badge :tone="$st">{{ $sl }}</x-badge></dd>
                    <dt>Automation</dt><dd><x-badge :tone="$client->automation_enabled ? 'primary' : 'neutral'">{{ $client->automation_enabled ? 'On' : 'Off' }}</x-badge></dd>
                    <dt>GSC property</dt><dd class="mono">{{ $client->gsc_property ?? '—' }}</dd>
                    <dt>Created</dt><dd>{{ Format::dateTime($client->created_at) }}</dd>
                    <dt>Last data fetch</dt><dd>{{ Format::dateTime($client->last_data_fetch_at) }}</dd>
                    <dt>Last analysis</dt><dd>{{ Format::dateTime($client->last_analysis_at) }}</dd>
                    <dt>Team</dt><dd>{{ $client->users->pluck('name')->join(', ') ?: 'Administrators only' }}</dd>
                    @if($client->notes)<dt>Notes</dt><dd>{{ $client->notes }}</dd>@endif
                </dl>
                @can('manage', $client)
                    <hr>
                    <div class="d-flex flex-wrap gap-2">
                        <form method="POST" action="{{ route('clients.status', $client) }}" data-confirm="{{ $client->isActive() ? 'Deactivate '.$client->name.'? All data is preserved, but no new fetches or automated runs will happen until it is activated again.' : 'Activate '.$client->name.'?' }}" data-confirm-title="{{ $client->isActive() ? 'Deactivate client' : 'Activate client' }}" data-confirm-button="{{ $client->isActive() ? 'Deactivate' : 'Activate' }}" data-confirm-variant="{{ $client->isActive() ? 'danger' : 'primary' }}">
                            @csrf @method('PATCH')
                            <x-button variant="{{ $client->isActive() ? 'soft-danger' : 'light-soft' }}" size="sm" icon="power">{{ $client->isActive() ? 'Deactivate' : 'Activate' }}</x-button>
                        </form>
                        @if($client->isActive())
                        <form method="POST" action="{{ route('clients.automation', $client) }}" data-confirm="{{ $client->automation_enabled ? 'Turn weekly automation off for this client?' : 'Turn weekly automation on for this client? It runs on the weekly schedule once automation is switched on globally and a valid GSC connection exists.' }}" data-confirm-title="Automation" data-confirm-button="{{ $client->automation_enabled ? 'Turn off' : 'Turn on' }}">
                            @csrf @method('PATCH')
                            <x-button variant="light-soft" size="sm" icon="zap">Automation: {{ $client->automation_enabled ? 'turn off' : 'turn on' }}</x-button>
                        </form>
                        @endif
                    </div>
                @endcan
            </x-card>
        </div>

        <div class="col-lg-7">
            <x-card title="Google Search Console" subtitle="Read-only access to Search Analytics data.">
                <x-slot:actions><x-badge :tone="$ct">{{ $cl }}</x-badge></x-slot:actions>

                @if($conn?->isConnected())
                    <dl class="kv mb-3">
                        <dt>Property</dt><dd class="mono">{{ $conn->property_identifier }}</dd>
                        <dt>Access method</dt><dd>{{ $conn->auth_type === 'oauth' ? 'Google account (OAuth 2.0, offline)' : 'Service account' }}</dd>
                        <dt>Permission level</dt><dd>{{ $conn->permission_level ?? '—' }}</dd>
                        <dt>Connected</dt><dd>{{ Format::dateTime($conn->connected_at) }}</dd>
                        <dt>Last connection test</dt><dd>
                            @if($conn->last_tested_at)
                                {{ Format::dateTime($conn->last_tested_at) }} — <x-badge :tone="$conn->last_test_ok ? 'success' : 'danger'">{{ $conn->last_test_ok ? 'Passed' : 'Failed' }}</x-badge>
                            @else Not tested yet @endif
                        </dd>
                    </dl>
                    @if($conn->last_error)<x-alert type="danger"><strong>Last error:</strong> {{ $conn->last_error }}</x-alert>@endif
                    @can('manage', $client)
                        <div class="d-flex flex-wrap gap-2">
                            <form method="POST" action="{{ route('gsc.test', $client) }}">@csrf <x-button variant="light-soft" size="sm" icon="refresh-cw" loading="Testing…">Test connection</x-button></form>
                            <x-button variant="light-soft" size="sm" icon="link" href="{{ route('gsc.properties', ['client' => $client, 'method' => $conn->auth_type]) }}">Change property</x-button>
                            <form method="POST" action="{{ route('gsc.disconnect', $client) }}" data-confirm="Disconnect Search Console for {{ $client->name }}? Stored credentials for this client are deleted. Previously collected data is kept." data-confirm-title="Disconnect Search Console" data-confirm-button="Disconnect" data-confirm-variant="danger">
                                @csrf @method('DELETE')<x-button variant="soft-danger" size="sm" icon="unlink">Disconnect</x-button>
                            </form>
                        </div>
                    @endcan
                @else
                    @if($conn?->status === 'revoked' || $conn?->status === 'error')
                        <x-alert type="danger"><strong>Connection problem:</strong> {{ $conn->last_error ?? 'Access was lost.' }} Reconnect below.</x-alert>
                    @endif
                    <p class="text-secondary">Not connected. Choose how this client's Search Console property is accessed.</p>
                    @can('manage', $client)
                        <div class="row g-3">
                            <div class="col-md-6">
                                <div class="border rounded-3 p-3 h-100">
                                    <div class="fw-semibold mb-1">Service account <x-badge tone="primary" class="ms-1">Recommended</x-badge></div>
                                    @if($serviceAccountEmail)
                                        <p class="small text-secondary mb-2">Add this address as a user (Restricted is enough) in the client's Search Console property, then load the properties:</p>
                                        <div class="mono small bg-light rounded p-2 mb-2 text-break user-select-all">{{ $serviceAccountEmail }}</div>
                                        <x-button size="sm" icon="plug" href="{{ route('gsc.properties', ['client' => $client, 'method' => 'service_account']) }}">Load properties</x-button>
                                    @else
                                        <p class="small text-secondary mb-2">No service account key is configured yet.</p>
                                        <x-button variant="light-soft" size="sm" href="{{ route('settings.gsc') }}">Configure in Settings</x-button>
                                    @endif
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="border rounded-3 p-3 h-100">
                                    <div class="fw-semibold mb-1">Google account (OAuth)</div>
                                    @if($oauthConfigured)
                                        <p class="small text-secondary mb-2">Sign in with a Google account that already has access to the property. Read-only scope; the refresh token is stored encrypted.</p>
                                        <x-button size="sm" icon="key-round" href="{{ route('gsc.oauth.redirect', $client) }}">Authorize with Google</x-button>
                                    @else
                                        <p class="small text-secondary mb-2">OAuth client ID and secret are not configured.</p>
                                        <x-button variant="light-soft" size="sm" href="{{ route('settings.gsc') }}">Configure in Settings</x-button>
                                    @endif
                                </div>
                            </div>
                        </div>
                    @else
                        <p class="small text-secondary mb-0">An administrator must connect Search Console for this client.</p>
                    @endcan
                @endif
            </x-card>
        </div>

        <div class="col-12">
            <x-card title="Recent data fetches" subtitle="Each fetch is stored as an immutable evidence snapshot." flush>
                @if($runs->isEmpty())
                    <x-empty-state icon="database" title="No data fetched yet" text="Once Search Console is connected, fetch data from the GSC Performance page." />
                @else
                    <div class="table-scroll"><table class="table app-table">
                        <thead><tr><th>Run</th><th>Current period</th><th>Previous period</th><th>Search type</th><th>Status</th><th>Complete?</th><th>Started</th></tr></thead>
                        <tbody>
                        @foreach($runs as $r)
                            @php([$rt, $rl] = Format::runStatus($r->status))
                            <tr>
                                <td>#{{ $r->id }}</td>
                                <td>{{ Format::date($r->current_start) }} – {{ Format::date($r->current_end) }}</td>
                                <td>{{ Format::date($r->previous_start) }} – {{ Format::date($r->previous_end) }}</td>
                                <td>{{ $r->search_type }}</td>
                                <td><x-badge :tone="$rt">{{ $rl }}</x-badge></td>
                                <td>{{ ($r->completeness['is_complete'] ?? null) === null ? '—' : (($r->completeness['is_complete']) ? 'Yes' : 'No — data not final') }}</td>
                                <td>{{ Format::dateTime($r->started_at) }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table></div>
                @endif
            </x-card>
        </div>
    </div>
</x-layouts.app>
