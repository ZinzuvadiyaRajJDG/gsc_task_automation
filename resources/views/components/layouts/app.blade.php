@props(['title' => 'Dashboard', 'clientSelector' => false, 'active' => null, 'currentClient' => null])
@php($nav = app(\App\Services\Navigation::class)->build(auth()->user(), $active))
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title }} · {{ config('app.name') }}</title>
    <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Ccircle cx='16' cy='16' r='16' fill='%230f6bff'/%3E%3Cpath d='M9 20l5-6 4 4 5-8' stroke='white' stroke-width='2.5' fill='none' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E">
    @vite(['resources/scss/app.scss', 'resources/js/app.js'])
</head>
<body>
<a class="skip-link" href="#main">Skip to main content</a>

<header class="app-header">
    <button class="icon-btn" type="button" data-sidebar-toggle aria-label="Toggle navigation" aria-controls="sidebar" aria-expanded="true"><x-icon name="menu" style="width:20px;height:20px" /></button>
    <a href="{{ route('dashboard') }}" class="app-logo" aria-label="{{ config('app.name') }} home">
        <span class="app-logo__mark">SEO</span>
        <span class="app-logo__name">{{ config('app.name') }}<small>Task automation</small></span>
    </a>
    <form class="header-search" role="search" method="GET" action="{{ route('clients.index') }}">
        <x-icon name="search" />
        <label class="visually-hidden" for="globalSearch">Search clients</label>
        <input id="globalSearch" class="form-control" type="search" name="search" placeholder="Search clients…" autocomplete="off">
    </form>

    <div class="header-actions">
        @if($clientSelector)
            @php($opts = app(\App\Services\CurrentClient::class)->options(auth()->user()))
            @if($opts->isNotEmpty())
                <label class="visually-hidden" for="clientSwitch">Client</label>
                <select id="clientSwitch" class="form-select client-select" data-client-switch>
                    @foreach($opts as $o)
                        <option value="{{ request()->fullUrlWithQuery(['client' => $o->id, 'page' => null]) }}" @selected($currentClient?->id === $o->id)>{{ $o->name }}{{ $o->status !== 'active' ? ' (inactive)' : '' }}</option>
                    @endforeach
                </select>
            @endif
        @endif
        <div class="dropdown">
            <button class="user-btn" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="User menu">
                <span class="avatar">{{ auth()->user()->initials() }}</span>
                <span class="meta"><strong>{{ auth()->user()->name }}</strong><span>{{ auth()->user()->role === 'admin' ? 'Administrator' : 'SEO team member' }}</span></span>
                <x-icon name="chevron-down" style="width:14px;height:14px;color:var(--app-muted)" />
            </button>
            <ul class="dropdown-menu dropdown-menu-end" style="min-width:220px">
                <li class="px-3 py-2"><div class="fw-semibold">{{ auth()->user()->name }}</div><div class="small text-secondary">{{ auth()->user()->email }}</div></li>
                <li><hr class="dropdown-divider"></li>
                <li>
                    <form method="POST" action="{{ route('logout') }}">@csrf
                        <button class="dropdown-item" type="submit"><x-icon name="log-out" /> Sign out</button>
                    </form>
                </li>
            </ul>
        </div>
    </div>
</header>

<nav class="app-sidebar" id="sidebar" aria-label="Main navigation">
    @foreach($nav as $group)
        @if(!empty($group['label']))<div class="nav-label">{{ $group['label'] }}</div>@endif
        @foreach($group['items'] as $item)
            @if(!empty($item['children']))
                <button class="side-link {{ $item['active'] ? 'active' : '' }}" type="button" data-bs-toggle="collapse" data-bs-target="#nav-{{ $item['key'] }}" aria-expanded="{{ $item['active'] ? 'true' : 'false' }}" aria-controls="nav-{{ $item['key'] }}" title="{{ $item['label'] }}">
                    <x-icon :name="$item['icon']" /><span class="label">{{ $item['label'] }}</span><x-icon name="chevron-down" class="chev" />
                </button>
                <div class="collapse side-sub {{ $item['active'] ? 'show' : '' }}" id="nav-{{ $item['key'] }}">
                    @foreach($item['children'] as $child)
                        <a href="{{ $child['url'] }}" class="side-link {{ $child['active'] ? 'active' : '' }}" @if($child['active']) aria-current="page" @endif>
                            <span class="label">{{ $child['label'] }}</span>@if(!empty($child['soon']))<span class="soon">Soon</span>@endif
                        </a>
                    @endforeach
                </div>
            @else
                <a href="{{ $item['url'] }}" class="side-link {{ $item['active'] ? 'active' : '' }}" @if($item['active']) aria-current="page" @endif title="{{ $item['label'] }}">
                    <x-icon :name="$item['icon']" /><span class="label">{{ $item['label'] }}</span>
                    @if(!empty($item['soon']))<span class="soon">Soon</span>@elseif(isset($item['count']))<span class="count">{{ $item['count'] }}</span>@endif
                </a>
            @endif
        @endforeach
    @endforeach
</nav>
<div class="app-backdrop" aria-hidden="true"></div>

<main class="app-main" id="main" tabindex="-1">
    @if(session('status'))<x-alert type="success" dismiss>{{ session('status') }}</x-alert>@endif
    @if(session('error'))<x-alert type="danger">{{ session('error') }}</x-alert>@endif
    @if(session('warning'))<x-alert type="warning">{{ session('warning') }}</x-alert>@endif
    {{ $slot }}
</main>

<x-confirm-modal />
</body>
</html>
