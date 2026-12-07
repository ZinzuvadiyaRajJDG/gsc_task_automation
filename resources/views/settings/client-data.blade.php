@php use App\Support\Format; @endphp
<x-layouts.app title="Client Data" active="settings.client-data">
    <x-page-header title="Settings" subtitle="Clear one client's tasks and SEO opportunities so the next analysis starts fresh." />
    @include('settings._tabs', ['current' => 'settings.client-data'])

    <div class="row g-3">
        <div class="col-lg-7">
            <x-card title="Clear client data">
                <form method="GET" class="mb-3" aria-label="Choose client">
                    <label class="form-label" for="client">Client</label>
                    <select id="client" name="client" class="form-select" data-autosubmit>
                        <option value="">Choose a client…</option>
                        @foreach($clients as $c)<option value="{{ $c->id }}" @selected($client?->id === $c->id)>{{ $c->name }}</option>@endforeach
                    </select>
                    <noscript><button class="btn btn-light-soft mt-2">Show</button></noscript>
                </form>

                @if($client)
                    <p class="small fw-semibold mb-1">Stored for {{ $client->name }}</p>
                    <ul class="list-unstyled small mb-3">
                        <li class="d-flex justify-content-between py-1 border-bottom"><span>Tasks (with review history and activity)</span><strong>{{ Format::num($summary['tasks']) }}</strong></li>
                        <li class="d-flex justify-content-between py-1 border-bottom"><span>SEO opportunities</span><strong>{{ Format::num($summary['opportunities']) }}</strong></li>
                        <li class="d-flex justify-content-between py-1 border-bottom"><span>Analysis runs</span><strong>{{ Format::num($summary['analyses']) }}</strong></li>
                        <li class="d-flex justify-content-between py-1"><span>Search Console fetches ({{ Format::num($summary['gsc_rows']) }} stored rows)</span><strong>{{ Format::num($summary['fetches']) }}</strong></li>
                    </ul>

                    @if($busy)
                        <x-alert type="warning" class="mb-0">{{ $busy }}</x-alert>
                    @else
                        <form method="POST" action="{{ route('settings.client-data.destroy') }}" data-confirm="Permanently delete the selected data for {{ $client->name }}? This cannot be undone." data-confirm-title="Clear client data" data-confirm-button="Clear data" data-confirm-variant="danger">
                            @csrf @method('DELETE')
                            <input type="hidden" name="client_id" value="{{ $client->id }}">
                            <div class="form-check mb-3">
                                <input type="hidden" name="include_history" value="0">
                                <input class="form-check-input" type="checkbox" id="include_history" name="include_history" value="1" @checked(old('include_history', '1') === '1')>
                                <label class="form-check-label" for="include_history">Also delete analysis history and stored Search Console data</label>
                                <div class="form-text mt-0">Recommended for a completely fresh search. Untick to remove only tasks and opportunities and keep past analyses and fetched data.</div>
                            </div>
                            <label class="form-label" for="confirm_name">Type <strong>{{ $client->name }}</strong> to confirm</label>
                            <input id="confirm_name" name="confirm_name" type="text" class="form-control mb-1 @error('confirm_name') is-invalid @enderror" autocomplete="off" required>
                            @error('confirm_name')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                            <x-button variant="danger" icon="eraser" class="mt-2">Clear client data</x-button>
                        </form>
                    @endif
                @else
                    <p class="small text-secondary mb-0">Choose a client to see what is stored for it.</p>
                @endif
            </x-card>
        </div>
        <div class="col-lg-5">
            <x-card title="What is kept">
                <ul class="small ps-3 mb-0">
                    <li>The client itself, its Search Console connection, its users and its SEO rule overrides.</li>
                    <li>The activity log and the AI request log, which are audit records.</li>
                    <li>Weekly automation history. If this week's automatic run already happened, use <strong>Run analysis</strong> for a fresh search now.</li>
                </ul>
            </x-card>
        </div>
    </div>
</x-layouts.app>
