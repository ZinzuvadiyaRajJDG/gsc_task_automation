@props(['variant' => 'primary', 'icon' => null, 'href' => null, 'size' => null, 'loading' => null])
@php($cls = trim('btn btn-'.$variant.' '.($size ? 'btn-'.$size : '')))
@if($href)
    <a href="{{ $href }}" {{ $attributes->merge(['class' => $cls]) }}>@if($icon)<x-icon :name="$icon" />@endif{{ $slot }}</a>
@else
    <button {{ $attributes->merge(['type' => 'submit', 'class' => $cls]) }} @if($loading) data-loading-text="{{ $loading }}" @endif>@if($icon)<x-icon :name="$icon" />@endif{{ $slot }}</button>
@endif
