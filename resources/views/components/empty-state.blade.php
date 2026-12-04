@props(['icon' => 'info', 'title', 'text' => null])
<div class="empty-state">
    <div class="empty-icon"><x-icon :name="$icon" style="width:22px;height:22px" /></div>
    <h3>{{ $title }}</h3>
    @if($text)<p>{{ $text }}</p>@endif
    {{ $slot }}
</div>
