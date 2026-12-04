@php use App\Support\Format; @endphp
<x-layouts.app title="Run analysis" active="analysis.index">
    <x-page-header title="Run analysis" subtitle="Fetch (or reuse) Search Console data, compare two seven-day periods, detect opportunities and draft up to three tasks for review." />
    @if($errors->any())<x-alert type="danger"><strong>Check the form:</strong><ul>@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></x-alert>@endif

    @if($clients->isEmpty())
        <x-card><x-empty-state icon="building-2" title="No active client available" text="Analyses run for active clients you can access. Administrators can add or reactivate a client; team members need an assignment." /></x-card>
    @else
    <div class="row g-3">
        <div class="col-xl-8">
            <x-card title="Analysis settings" :subtitle="'Reporting timezone '.config('gsc.reporting_timezone')">
                <form method="POST" action="{{ route('analysis.store') }}" data-period-form id="analysisForm">
                    @csrf
                    <div class="row g-3">
                        <div class="col-md-6"><label class="form-label" for="client_id">Client</label>
                            <select class="form-select" id="client_id" name="client_id" data-nav-url="{{ route('analysis.create') }}?client=">
                                @foreach($clients as $c)<option value="{{ $c->id }}" @selected($selected->id === $c->id)>{{ $c->name }}{{ $c->gscConnection?->isConnected() ? '' : ' (Search Console not connected)' }}</option>@endforeach
                            </select></div>
                        <div class="col-md-6"><label class="form-label" for="search_type">Search type</label>
                            <select class="form-select" id="search_type" name="search_type">@foreach(config('gsc.search_types') as $t)<option value="{{ $t }}" @selected(old('search_type', 'web') === $t)>{{ $t === 'web' ? 'Web' : ucfirst($t) }}</option>@endforeach</select></div>
                        @foreach(['current_start' => 'Current start', 'current_end' => 'Current end', 'previous_start' => 'Previous start', 'previous_end' => 'Previous end'] as $n => $l)
                            <div class="col-6 col-md-3"><label class="form-label" for="{{ $n }}">{{ $l }}</label><input class="form-control" type="date" id="{{ $n }}" name="{{ $n }}" value="{{ old($n, $periods->{\Illuminate\Support\Str::camel($n)}) }}" required></div>
                        @endforeach
                        <div class="col-12">
                            <div class="form-check"><input class="form-check-input" type="checkbox" id="use_stored" name="use_stored" value="1" @checked(old('use_stored'))><label class="form-check-label" for="use_stored">Use the stored snapshot for these dates <span class="text-secondary">(no new request to Google; fails if none exists)</span></label></div>
                            <div class="form-check mt-1"><input class="form-check-input" type="checkbox" id="iqp" name="include_query_pages" value="1" @checked(old('include_query_pages'))><label class="form-check-label" for="iqp">Also collect query ↔ page associations <span class="text-secondary">(lets query findings name a confirmed page)</span></label></div>
                        </div>
                    </div>
                    @if($active)
                        <x-alert type="warning" class="mt-3 mb-0">An analysis (#{{ $active->id }}) is already active for this client. Starting another opens that one instead. <a href="{{ route('analysis.show', $active) }}">View it</a>.</x-alert>
                    @endif
                    <div class="d-flex flex-wrap gap-2 mt-3">
                        <x-button icon="play" loading="Starting…">Run analysis</x-button>
                        <x-button variant="light-soft" href="{{ route('analysis.index') }}">Cancel</x-button>
                    </div>
                </form>
            </x-card>
        </div>
        <div class="col-xl-4">
            <x-card title="Before you run">
                <ul class="small ps-3 mb-0">
                    <li>Stages shown on the next page are real; each one reports what actually happened.</li>
                    <li>At most <strong>3</strong> task drafts are created per client per cycle. Zero is a valid result.</li>
                    <li>Repeated runs never duplicate an open task; new evidence is attached to it.</li>
                    <li>If the browser is closed mid-run, the run resumes from its last stage, or can be retried.</li>
                </ul>
            </x-card>
            <x-card class="mt-3" title="Gemini">
                @if($geminiReason)
                    <x-alert type="warning" class="mb-0 small">Task drafting is not ready: {{ $geminiReason }} Detection still runs and opportunities are kept; drafting can be done later from the Opportunities page.@if(auth()->user()->isAdmin()) <a href="{{ route('settings.gemini') }}">Gemini settings</a>@endif</x-alert>
                @else
                    <x-badge tone="success">Configured</x-badge> <span class="small text-secondary">Only verified numbers are sent; no secrets.</span>
                @endif
            </x-card>
        </div>
    </div>
    @endif
</x-layouts.app>
