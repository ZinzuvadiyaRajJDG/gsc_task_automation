@php($editing = $client->exists)
<x-layouts.app :title="$editing ? 'Edit client' : 'Add client'" active="clients">
    <x-page-header :title="$editing ? 'Edit '.$client->name : 'Add client'" subtitle="Client details. Search Console is connected afterwards from the client page.">
        <x-slot:actions><x-button variant="light-soft" href="{{ $editing ? route('clients.show', $client) : route('clients.index') }}">Cancel</x-button></x-slot:actions>
    </x-page-header>

    @if($errors->any())
        <x-alert type="danger">Please fix the highlighted fields.</x-alert>
    @endif

    <form method="POST" action="{{ $editing ? route('clients.update', $client) : route('clients.store') }}" novalidate>
        @csrf @if($editing) @method('PUT') @endif
        <div class="row g-3">
            <div class="col-lg-8">
                <x-card title="Client details">
                    <x-field name="name" label="Client name" :value="$client->name" required />
                    <x-field name="website_url" label="Website URL" :value="$client->website_url" placeholder="https://example.com/" required
                        help="Used to detect duplicates. This is not assumed to equal the Search Console property." />
                    <x-field name="notes" label="Notes" type="textarea" :value="$client->notes" />
                </x-card>
            </div>
            <div class="col-lg-4">
                <x-card title="Team access" subtitle="SEO team members only see clients they are assigned to.">
                    @forelse($members as $m)
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" name="users[]" value="{{ $m->id }}" id="u{{ $m->id }}" @checked(in_array($m->id, old('users', $assigned)))>
                            <label class="form-check-label" for="u{{ $m->id }}">{{ $m->name }}<span class="d-block cell-sub">{{ $m->email }}</span></label>
                        </div>
                    @empty
                        <p class="text-secondary mb-0">No active team members yet. Administrators can already access every client.</p>
                    @endforelse
                    @error('users.*')<div class="text-danger small">{{ $message }}</div>@enderror
                </x-card>
            </div>
        </div>
        <div class="mt-3 d-flex gap-2"><x-button loading="Saving…" icon="check">{{ $editing ? 'Save changes' : 'Create client' }}</x-button></div>
    </form>
</x-layouts.app>
