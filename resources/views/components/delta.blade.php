{{-- Change indicator. $lowerIsBetter flips colour semantics (average position). $value null => not comparable. --}}
@props(['value' => null, 'suffix' => '%', 'lowerIsBetter' => false, 'decimals' => 1, 'note' => null])
@if($value === null)
    <span class="delta delta--flat" @if($note) title="{{ $note }}" @endif><x-icon name="minus" /> n/a</span>
@else
    @php($good = $lowerIsBetter ? $value < 0 : $value > 0)
    @php($cls = abs($value) < 0.005 ? 'flat' : ($good ? 'good' : 'bad'))
    <span class="delta delta--{{ $cls }}">
        <x-icon :name="$value > 0.004 ? 'arrow-up-right' : ($value < -0.004 ? 'arrow-down-right' : 'minus')" />
        {{ $value > 0 ? '+' : '' }}{{ number_format($value, $decimals) }}{{ $suffix }}
        <span class="visually-hidden">({{ $cls === 'good' ? 'improvement' : ($cls === 'bad' ? 'decline' : 'no change') }})</span>
    </span>
@endif
