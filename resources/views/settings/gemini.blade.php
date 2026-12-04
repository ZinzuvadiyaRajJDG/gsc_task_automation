@php use App\Support\Format; @endphp
<x-layouts.app title="Google Gemini" active="settings.gemini">
    <x-page-header title="Settings" subtitle="Google Gemini Developer API (Google AI Studio)." />
    @include('settings._tabs', ['current' => 'settings.gemini'])
    @if($errors->any())<x-alert type="danger">{{ $errors->first() }}</x-alert>@endif
    <div class="row g-3">
        <div class="col-lg-7">
            <x-card title="Configuration">
                <form method="POST" action="{{ route('settings.gemini.update') }}" autocomplete="off">
                    @csrf @method('PUT')
                    <x-field name="api_key" label="API key" type="password" :placeholder="$maskedKey ?? 'Paste a key from Google AI Studio'" autocomplete="new-password"
                        help="Stored encrypted and never shown again. Leave blank to keep the current key." />
                    <x-field name="model" label="Model ID" :value="$model" placeholder="Exact Gemini Flash model ID" help="Not hard-coded: copy a currently available Flash model ID from Google AI Studio and verify it with Test connection." />
                    <div class="row">
                        <x-field class="col-md-4" name="timeout" label="Timeout (s)" type="number" :value="$timeout" required />
                        <x-field class="col-md-4" name="max_retries" label="Max retries" type="number" :value="$retries" required />
                        <x-field class="col-md-4" name="max_output_tokens" label="Max output tokens" type="number" :value="$maxTokens" required />
                    </div>
                    <x-field name="daily_request_limit" label="Daily request budget" type="number" :value="old('daily_request_limit', $dailyLimit)" help="Maximum task-generation requests per day. Protects free-tier quota and cost." />
                    <div class="form-check form-switch mb-3"><input class="form-check-input" type="checkbox" role="switch" id="enabled" name="enabled" value="1" @checked(old('enabled', $enabled))><label class="form-check-label" for="enabled">Enable Gemini task generation</label></div>
                    <div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="data_use_ack" name="data_use_ack" value="1" @checked(old('data_use_ack', $ack))><label class="form-check-label" for="data_use_ack">I have verified the Gemini tier, free-tier availability, data-use terms and quotas for this AI Studio project and authorise sending <strong>qualified findings only</strong> (client name, website, affected URL/query, verified metrics) to Gemini.</label>
                        <div class="form-text">Free-tier content may be used by Google to improve its products; paid-tier content is not. Without this confirmation the application never sends client data to Gemini.</div></div>
                    <x-button icon="check" loading="Saving…">Save settings</x-button>
                </form>
            </x-card>
        </div>
        <div class="col-lg-5">
            <x-card title="Connection status">
                @php($ok = $status['ok'])
                <p class="mb-2">@if($ok === true)<x-badge tone="success">Connected</x-badge>@elseif($ok === false)<x-badge tone="danger">Test failed</x-badge>@else<x-badge tone="neutral">Not tested</x-badge>@endif</p>
                <dl class="kv" style="grid-template-columns:110px 1fr">
                    <dt>API key</dt><dd>{{ $maskedKey ?? 'Not set' }}</dd>
                    <dt>Model</dt><dd class="mono">{{ $model ?: 'Not set' }}</dd>
                    <dt>Last test</dt><dd>{{ $status['at'] ? Format::dateTime(\Illuminate\Support\Carbon::parse($status['at'])) : '—' }}</dd>
                    <dt>Result</dt><dd>{{ $status['message'] ?? '—' }}</dd>
                </dl>
                <dl class="kv mt-2" style="grid-template-columns:110px 1fr">
                    <dt>Generation</dt><dd>@if($notReady)<x-badge tone="warning">Not ready</x-badge> <span class="small text-muted">{{ $notReady }}</span>@else<x-badge tone="success">Ready</x-badge>@endif</dd>
                    <dt>Usage today</dt><dd>{{ $usedToday }} / {{ $dailyLimit }} requests <span class="small text-muted">(Google does not expose remaining quota through the API; check AI Studio)</span></dd>
                    <dt>Last success</dt><dd>{{ $lastOk ? Format::dateTime($lastOk->responded_at).' · '.($lastOk->model) : '—' }}</dd>
                    <dt>Last failure</dt><dd>{{ $lastFail ? Format::dateTime($lastFail->responded_at ?? $lastFail->requested_at).' · '.\Illuminate\Support\Str::limit($lastFail->error_message, 90) : '—' }}</dd>
                </dl>
                <form class="mt-3" method="POST" action="{{ route('settings.gemini.test') }}">@csrf<x-button variant="light-soft" icon="plug" loading="Testing…">Test connection</x-button></form>
                <x-alert type="info" class="mt-3 mb-0">“Connected” is shown only after a real request to the Gemini API succeeds. Before sending any client data, confirm free-tier availability, data-use terms and quotas for your AI Studio project.</x-alert>
            </x-card>
        </div>
    </div>
</x-layouts.app>
