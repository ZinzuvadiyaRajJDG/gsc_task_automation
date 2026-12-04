@props(['title' => null, 'subtitle' => null, 'flush' => false, 'id' => null])
<section {{ $attributes->class('app-card') }} @if($id) id="{{ $id }}" @endif>
    @if($title || isset($actions))
        <div class="app-card__head">
            <div>
                @if($title)<h2 class="app-card__title">{{ $title }}</h2>@endif
                @if($subtitle)<p class="app-card__sub">{{ $subtitle }}</p>@endif
            </div>
            @isset($actions)<div class="d-flex align-items-center gap-2 flex-wrap">{{ $actions }}</div>@endisset
        </div>
    @endif
    <div class="app-card__body {{ $flush ? 'app-card__body--flush' : '' }}">{{ $slot }}</div>
</section>
