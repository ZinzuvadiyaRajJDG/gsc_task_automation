@php($editing = $user->exists)
<x-layouts.app :title="$editing ? 'Edit user' : 'Add user'" active="settings.users">
    <x-page-header :title="$editing ? 'Edit '.$user->name : 'Add user'" subtitle="There is no public registration — users are created here by an administrator.">
        <x-slot:actions><x-button variant="light-soft" href="{{ route('users.index') }}">Cancel</x-button></x-slot:actions>
    </x-page-header>
    <form method="POST" action="{{ $editing ? route('users.update', $user) : route('users.store') }}" novalidate>
        @csrf @if($editing) @method('PUT') @endif
        <div class="row"><div class="col-lg-7">
            <x-card>
                <x-field name="name" label="Full name" :value="$user->name" required />
                <x-field name="email" label="Email address" type="email" :value="$user->email" required autocomplete="off" />
                <x-field name="role" label="Role" :options="['member' => 'SEO team member — works on assigned clients', 'admin' => 'Administrator — full access']" :value="$user->role" required />
                <x-field name="password" :label="$editing ? 'New password (leave blank to keep)' : 'Password'" type="password" :required="!$editing" autocomplete="new-password" help="At least 12 characters with upper- and lower-case letters and a number." />
                <x-field name="password_confirmation" label="Confirm password" type="password" :required="!$editing" autocomplete="new-password" />
                <x-button icon="check" loading="Saving…">{{ $editing ? 'Save changes' : 'Create user' }}</x-button>
            </x-card>
        </div></div>
    </form>
</x-layouts.app>
