{{-- Sortable table header. Keeps current query string, toggles direction. --}}
@props(['col', 'label', 'sort' => null, 'dir' => 'desc', 'num' => false])
@php($active = $sort === $col)
@php($next = $active && $dir === 'desc' ? 'asc' : 'desc')
<th scope="col" class="{{ $num ? 'num' : '' }}" aria-sort="{{ $active ? ($dir === 'asc' ? 'ascending' : 'descending') : 'none' }}">
    <a class="sort {{ $active ? 'is-active' : '' }}" href="{{ request()->fullUrlWithQuery(['sort' => $col, 'dir' => $next, 'page' => null]) }}">{{ $label }}<x-icon :name="$active ? ($dir === 'asc' ? 'arrow-up' : 'arrow-down') : 'arrow-up-down'" /></a>
</th>
