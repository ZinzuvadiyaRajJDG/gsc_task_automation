@props(['type' => 'info', 'dismiss' => false])
@php($icons = ['success' => 'circle-check', 'danger' => 'circle-alert', 'warning' => 'triangle-alert', 'info' => 'info'])
<div {{ $attributes->class(['app-alert', 'app-alert--'.$type]) }} role="{{ in_array($type, ['danger', 'warning']) ? 'alert' : 'status' }}" @if($dismiss) data-autodismiss @endif>
    <x-icon :name="$icons[$type] ?? 'info'" />
    <div class="flex-grow-1">{{ $slot }}</div>
</div>
