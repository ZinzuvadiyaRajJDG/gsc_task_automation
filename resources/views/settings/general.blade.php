<x-layouts.app title="Settings" active="settings.general">
    <x-page-header title="Settings" subtitle="General configuration." />
    @include('settings._tabs', ['current' => 'settings.general'])
    <div class="row g-3">
        <div class="col-lg-7">
            <x-card title="General">
                <form method="POST" action="{{ route('settings.general.update') }}">
                    @csrf @method('PUT')
                    <x-field name="organisation" label="Organisation name" :value="\App\Models\ApplicationSetting::where('key','general.organisation')->value('value')" help="Shown in reports (optional)." />
                    <x-field name="timezone" label="Default application timezone" :options="array_combine($timezones, $timezones)" :value="$defaultTz" required help="Default: Asia/Kolkata. Used for scheduling and display of run times." />
                    <x-button icon="check" loading="Saving…">Save settings</x-button>
                </form>
            </x-card>
        </div>
        <div class="col-lg-5">
            <x-card title="Reporting dates">
                <dl class="kv" style="grid-template-columns:150px 1fr">
                    <dt>Application timezone</dt><dd>{{ $timezone }}</dd>
                    <dt>GSC reporting timezone</dt><dd>{{ $reportingTz }} <span class="d-block cell-sub">Search Console reports in Pacific Time. Kept separate from the scheduling timezone.</span></dd>
                    <dt>Finalisation lag</dt><dd>{{ $lag }} days <span class="d-block cell-sub">A date is treated as final only this many days after it ends (configurable via GSC_MIN_LAG_DAYS).</span></dd>
                </dl>
            </x-card>
        </div>
    </div>
</x-layouts.app>
