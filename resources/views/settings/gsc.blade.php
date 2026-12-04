<x-layouts.app title="GSC Integration" active="settings.gsc">
    <x-page-header title="Settings" subtitle="Google Search Console integration." />
    @include('settings._tabs', ['current' => 'settings.gsc'])
    @if($errors->any())<x-alert type="danger">{{ $errors->first() }}</x-alert>@endif
    <div class="row g-3">
        <div class="col-lg-6">
            <x-card title="Service account" subtitle="Recommended for unattended weekly runs.">
                <x-slot:actions>@if($serviceAccountEmail)<x-badge tone="success">Configured</x-badge>@else<x-badge tone="neutral">Not configured</x-badge>@endif</x-slot:actions>
                @if($serviceAccountEmail)
                    <dl class="kv mb-3" style="grid-template-columns:110px 1fr"><dt>Email</dt><dd class="mono text-break user-select-all">{{ $serviceAccountEmail }}</dd><dt>Project</dt><dd>{{ $serviceAccountProject ?? '—' }}</dd><dt>Private key</dt><dd>Stored encrypted; never displayed</dd></dl>
                    <x-alert type="info">Add this email as a user on every client property in Search Console (Settings → Users and permissions). Restricted access is sufficient for read-only data.</x-alert>
                @endif
                <form method="POST" action="{{ route('settings.gsc.service-account') }}" enctype="multipart/form-data">
                    @csrf @method('PUT')
                    <div class="mb-3"><label class="form-label" for="key_file">Service account JSON key</label><input class="form-control" type="file" id="key_file" name="key_file" accept="application/json,.json"><div class="form-text">Create it in Google Cloud Console → IAM → Service accounts → Keys. Enable the “Search Console API” on the project.</div></div>
                    <x-button icon="key-round" loading="Saving…">{{ $serviceAccountEmail ? 'Replace key' : 'Save key' }}</x-button>
                </form>
                @if($serviceAccountEmail)
                    <form class="mt-2" method="POST" action="{{ route('settings.gsc.service-account.remove') }}" data-confirm="Remove the service account key? Clients connected through it will need to be reconnected." data-confirm-title="Remove key" data-confirm-button="Remove" data-confirm-variant="danger">@csrf @method('DELETE')<x-button variant="soft-danger" size="sm" icon="x">Remove key</x-button></form>
                @endif
            </x-card>
        </div>
        <div class="col-lg-6">
            <x-card title="Google OAuth client" subtitle="Alternative when the service account cannot be added to a property.">
                <x-slot:actions>@if($oauthClientId && $oauthSecretSet)<x-badge tone="success">Configured</x-badge>@else<x-badge tone="neutral">Not configured</x-badge>@endif</x-slot:actions>
                <form method="POST" action="{{ route('settings.gsc.oauth') }}">
                    @csrf @method('PUT')
                    <x-field name="client_id" label="OAuth client ID" :value="$oauthClientId" required />
                    <x-field name="client_secret" label="OAuth client secret" type="password" :required="!$oauthSecretSet" :help="$oauthSecretSet ? 'A secret is stored (encrypted). Leave blank to keep it.' : null" autocomplete="new-password" />
                    <div class="mb-3"><label class="form-label" for="ru">Authorised redirect URI</label><input id="ru" class="form-control mono" readonly value="{{ $redirectUri }}" data-select-on-click><div class="form-text">Add exactly this URI to the OAuth client in Google Cloud Console.</div></div>
                    <x-button icon="check" loading="Saving…">Save OAuth client</x-button>
                </form>
                @if($oauthClientId)
                    <form class="mt-2" method="POST" action="{{ route('settings.gsc.oauth.remove') }}" data-confirm="Remove the OAuth client? Clients connected through Google sign-in will need to be reconnected." data-confirm-title="Remove OAuth client" data-confirm-button="Remove" data-confirm-variant="danger">@csrf @method('DELETE')<x-button variant="soft-danger" size="sm" icon="x">Remove OAuth client</x-button></form>
                @endif
                <x-alert type="warning" class="mt-3 mb-0"><strong>Unattended runs:</strong> refresh tokens issued while the OAuth consent screen is in “Testing” mode expire after 7 days. Publish the consent screen (or use an Internal Workspace app) before relying on weekly automation.</x-alert>
            </x-card>
        </div>
    </div>
</x-layouts.app>
