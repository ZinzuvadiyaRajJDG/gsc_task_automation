<x-layouts.app title="Select property" active="clients">
    <x-page-header title="Select Search Console property" :subtitle="$client->name.' — '.$client->website_url">
        <x-slot:actions><x-button variant="light-soft" href="{{ route('clients.show', $client) }}" icon="chevron-left">Back to client</x-button></x-slot:actions>
    </x-page-header>

    <x-alert type="info">The property identifier is chosen explicitly from what Google reports — it is not guessed from the website URL. Domain properties look like <span class="mono">sc-domain:example.com</span>; URL-prefix properties like <span class="mono">https://example.com/</span>.</x-alert>

    @if($error)
        <x-alert type="danger"><strong>Could not load properties.</strong> {{ $error }}
            @if($method === 'service_account' && $serviceAccountEmail)<br>Make sure <span class="mono">{{ $serviceAccountEmail }}</span> has been added as a user on the property in Search Console.@endif
        </x-alert>
    @endif

    <x-card :title="count($sites).' accessible '.Str::plural('property', count($sites))" flush>
        @if(empty($sites))
            <x-empty-state icon="globe" title="No properties available" text="These credentials cannot see any Search Console property yet. Grant access in Search Console (Settings → Users and permissions), then reload." />
            <div class="text-center pb-4"><x-button variant="light-soft" icon="refresh-cw" href="{{ request()->fullUrl() }}">Reload</x-button></div>
        @else
            <form method="POST" action="{{ route('gsc.select', $client) }}" data-confirm="Use the selected property for {{ $client->name }}? A live test request is sent to verify access." data-confirm-title="Connect property" data-confirm-button="Connect">
                @csrf
                <input type="hidden" name="method" value="{{ $method }}">
                <div class="table-scroll"><table class="table app-table">
                    <thead><tr><th style="width:48px"><span class="visually-hidden">Select</span></th><th>Property</th><th>Type</th><th>Permission</th></tr></thead>
                    <tbody>
                    @foreach($sites as $s)
                        <tr>
                            <td><input class="form-check-input" type="radio" name="property" id="p{{ $loop->index }}" value="{{ $s['siteUrl'] }}" @disabled(!$s['usable']) @checked($client->gsc_property === $s['siteUrl']) required></td>
                            <td><label for="p{{ $loop->index }}" class="mono">{{ $s['siteUrl'] }}</label></td>
                            <td>{{ str_starts_with($s['siteUrl'], 'sc-domain:') ? 'Domain' : 'URL prefix' }}</td>
                            <td>{{ $s['permissionLevel'] }} @unless($s['usable'])<x-badge tone="warning">Not usable</x-badge>@endunless</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
                <div class="p-3"><x-button icon="check" loading="Verifying…">Connect selected property</x-button></div>
            </form>
        @endif
    </x-card>
</x-layouts.app>
