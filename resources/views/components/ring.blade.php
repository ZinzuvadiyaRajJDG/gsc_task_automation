@props(['value' => 0, 'label' => null])
@php($v = max(0, min(100, (float) $value)))
@php($c = 2 * M_PI * 32)
<div class="ring" role="img" aria-label="{{ $label ?? round($v).'%' }}">
    <svg width="78" height="78" viewBox="0 0 78 78" aria-hidden="true">
        <circle class="ring-track" cx="39" cy="39" r="32" fill="none" stroke-width="9" />
        <circle class="ring-bar" cx="39" cy="39" r="32" fill="none" stroke-width="9" stroke-dasharray="{{ $c }}" stroke-dashoffset="{{ $c * (1 - $v / 100) }}" />
    </svg>
    <span class="ring-text">{{ round($v) }}%</span>
</div>
