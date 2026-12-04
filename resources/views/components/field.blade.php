@props(['name', 'label', 'type' => 'text', 'value' => null, 'help' => null, 'required' => false, 'options' => null, 'placeholder' => null, 'id' => null])
@php($id = $id ?? 'f_'.str_replace(['[', ']', '.'], '_', $name))
@php($val = old($name, $value))
<div {{ $attributes->only('class')->class(['mb-3']) }}>
    <label class="form-label" for="{{ $id }}">{{ $label }}@if($required) <span class="text-danger" aria-hidden="true">*</span>@endif</label>
    @if($options !== null)
        <select id="{{ $id }}" name="{{ $name }}" class="form-select @error($name) is-invalid @enderror" @required($required) aria-describedby="{{ $id }}_h" {{ $attributes->except('class') }}>
            @foreach($options as $k => $v)
                <option value="{{ $k }}" @selected((string) $val === (string) $k)>{{ $v }}</option>
            @endforeach
        </select>
    @elseif($type === 'textarea')
        <textarea id="{{ $id }}" name="{{ $name }}" rows="{{ $attributes->get('rows', 3) }}" class="form-control @error($name) is-invalid @enderror" placeholder="{{ $placeholder }}" @required($required) aria-describedby="{{ $id }}_h" {{ $attributes->except(['class', 'rows']) }}>{{ $val }}</textarea>
    @else
        <input id="{{ $id }}" type="{{ $type }}" name="{{ $name }}" value="{{ $type === 'password' ? '' : $val }}" class="form-control @error($name) is-invalid @enderror" placeholder="{{ $placeholder }}" @required($required) aria-describedby="{{ $id }}_h" {{ $attributes->except('class') }}>
    @endif
    @error($name)<div class="invalid-feedback d-block" id="{{ $id }}_h">{{ $message }}</div>
    @elseif($help)<div class="form-text" id="{{ $id }}_h">{{ $help }}</div>@enderror
</div>
