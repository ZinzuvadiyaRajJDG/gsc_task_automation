@php($tabs = ['settings.general' => ['General', 'settings.general'], 'settings.gsc' => ['GSC Integration', 'settings.gsc'], 'settings.gemini' => ['Google Gemini', 'settings.gemini'], 'settings.rules' => ['SEO Rules', 'settings.rules'], 'settings.automation' => ['Automation', 'settings.automation'], 'settings.client-data' => ['Client Data', 'settings.client-data'],'settings.users' => ['User Management', 'users.index']])
<div class="app-tabs mb-3" style="padding:0">
    @foreach($tabs as $key => [$label, $route])
        <a href="{{ route($route) }}" class="{{ $current === $key ? 'active' : '' }}" @if($current === $key) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</div>
