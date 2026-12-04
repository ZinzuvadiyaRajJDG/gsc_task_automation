@php use App\Support\Format; @endphp
@php
    $fmt = function ($v) {
        if (is_array($v)) { return $v === [] ? 'none' : implode(', ', array_map(fn ($x) => is_string($x) ? (config("seo.categories.$x") ?? $x) : $x, $v)); }
        return is_bool($v) ? ($v ? 'yes' : 'no') : (string) $v;
    };
    $selected = old('rules.enabled_categories', $effective['enabled_categories']);
@endphp
<x-layouts.app title="SEO Rules" active="settings.rules">
    <x-page-header title="Settings" subtitle="Deterministic detection rules. These are editable starting values, not universal SEO standards." />
    @include('settings._tabs', ['current' => 'settings.rules'])
    @if($errors->any())<x-alert type="danger">Some values need attention: {{ $errors->first() }}</x-alert>@endif

    <div class="row g-3">
        <div class="col-xl-8">
            <x-card flush>
                <form method="GET" class="filter-bar" aria-label="Choose rule scope">
                    <label for="scope" class="fw-semibold">Editing</label>
                    <select id="scope" class="form-select" name="scope" data-autosubmit style="max-width:340px">
                        <option value="global" @selected(! $client)>Global defaults (all clients)</option>
                        @foreach($clients as $c)<option value="{{ $c->id }}" @selected($client?->id === $c->id)>Override for: {{ $c->name }}</option>@endforeach
                    </select>
                    <noscript><button class="btn btn-light-soft">Go</button></noscript>
                    <span class="text-secondary small">
                        @if($client) Values not overridden here inherit the global rules. @else Applies to every client without its own override. @endif
                    </span>
                </form>
                <form method="POST" action="{{ route('settings.rules.update') }}" class="p-3">
                    @csrf @method('PUT')
                    <input type="hidden" name="scope" value="{{ $client?->id ?? 'global' }}">
                    @foreach($definitions as $key => $def)
                        @php($err = $errors->first($key))
                        <div class="rule-row">
                            <div class="rule-label">
                                <label class="form-label mb-0" for="r_{{ $key }}">{{ $def['label'] }}</label>
                                <div class="form-text mt-0">{{ $def['help'] }}</div>
                                @if($client) <div class="form-text mt-0">Global value: <strong>{{ $fmt($globalValues[$key]) }}</strong></div> @endif
                            </div>
                            <div class="rule-input">
                                @if($key === 'enabled_categories')
                                    @foreach($categories as $ck => $cl)
                                        <div class="form-check"><input class="form-check-input" type="checkbox" id="cat_{{ $ck }}" name="rules[enabled_categories][]" value="{{ $ck }}" @checked(in_array($ck, (array) $selected, true))><label class="form-check-label" for="cat_{{ $ck }}">{{ $cl }}</label></div>
                                    @endforeach
                                @elseif($key === 'critical_urls')
                                    <textarea id="r_{{ $key }}" name="rules[critical_urls]" rows="4" class="form-control mono @if($err) is-invalid @endif" placeholder="https://example.com/key-page/">{{ old('rules.critical_urls', implode("\n", $effective['critical_urls'])) }}</textarea>
                                @else
                                    <input id="r_{{ $key }}" name="rules[{{ $key }}]" type="number" step="{{ $def['type'] === 'int' ? 1 : 'any' }}" min="{{ $def['min'] }}" max="{{ $def['max'] }}" value="{{ old('rules.'.$key, $effective[$key]) }}" class="form-control @if($err) is-invalid @endif" required aria-describedby="e_{{ $key }}">
                                @endif
                                @if($err)<div class="invalid-feedback d-block" id="e_{{ $key }}">{{ $err }}</div>@endif
                                <div class="mt-1"><x-badge :tone="$sources[$key] === 'client' ? 'primary' : ($sources[$key] === 'global' ? 'success' : 'neutral')">{{ $sources[$key] === 'client' ? 'Client override' : ($sources[$key] === 'global' ? 'Set globally' : 'Built-in default') }}</x-badge></div>
                            </div>
                        </div>
                    @endforeach
                    <div class="d-flex gap-2 flex-wrap mt-3">
                        <x-button icon="check" loading="Saving…">Save rules</x-button>
                    </div>
                </form>
                <form method="POST" action="{{ route('settings.rules.restore') }}" class="px-3 pb-3" data-confirm="{{ $client ? 'Remove all overrides for this client?' : 'Restore every global rule to its built-in default?' }}">
                    @csrf @method('DELETE')
                    <input type="hidden" name="scope" value="{{ $client?->id ?? 'global' }}">
                    <x-button variant="light-soft" icon="refresh-cw" :disabled="$overrideCount === 0">{{ $client ? 'Remove client overrides' : 'Restore built-in defaults' }}</x-button>
                </form>
            </x-card>
        </div>
        <div class="col-xl-4">
            <x-card title="How these rules are used">
                <ul class="small ps-3 mb-0">
                    <li>Every analysis stores a <strong>snapshot</strong> of the exact rules used, so past results stay reproducible after you edit them.</li>
                    <li>The task limit can never exceed <strong>3</strong> per client per cycle.</li>
                    <li>Business-critical URLs are the <em>only</em> source of page importance; it is never guessed from URL text.</li>
                    <li>Low CTR alone does not prove a metadata problem; the position range keeps attention on queries where a better snippet could plausibly matter.</li>
                </ul>
            </x-card>
            <x-card title="Change history" subtitle="{{ $client ? 'This client' : 'Global' }} · latest 25" class="mt-3" flush>
                @if($history->isEmpty())
                    <p class="text-secondary small p-3 mb-0">No changes yet.</p>
                @else
                    <div class="table-scroll"><table class="table app-table"><thead><tr><th>When</th><th>Rule</th><th>Change</th></tr></thead><tbody>
                        @foreach($history as $h)
                            <tr><td class="text-nowrap" title="{{ $h->user?->name ?? 'system' }}">{{ Format::dateTime($h->created_at) }}</td>
                                <td>{{ $definitions[$h->rule_key]['label'] ?? $h->rule_key }}</td>
                                <td>{{ $fmt($h->old_value) }} → {{ $h->new_value === null ? 'default' : $fmt($h->new_value) }}</td></tr>
                        @endforeach
                    </tbody></table></div>
                @endif
            </x-card>
        </div>
    </div>
</x-layouts.app>
