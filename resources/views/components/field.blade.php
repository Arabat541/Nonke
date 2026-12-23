@props(['name', 'label', 'type' => 'text', 'value' => null, 'hint' => null, 'required' => false])
@php $id = 'f-'.$name; $err = $errors->first($name); $current = old($name, $value); @endphp
<div {{ $attributes->only('class') }}>
    <label for="{{ $id }}" class="field-label">
        {{ $label }}@if (! $required)<span class="font-normal text-slate-500"> (facultatif)</span>@endif
    </label>
    <input id="{{ $id }}" name="{{ $name }}" type="{{ $type }}" value="{{ is_array($current) ? '' : $current }}"
           {{ $attributes->except('class')->merge(['class' => 'field-input']) }}
           @if ($required) required @endif
           @if ($err) aria-invalid="true" aria-describedby="{{ $id }}-error" @elseif ($hint) aria-describedby="{{ $id }}-hint" @endif>
    @if ($err)
        <p id="{{ $id }}-error" class="field-error">{{ $err }}</p>
    @elseif ($hint)
        <p id="{{ $id }}-hint" class="mt-1.5 text-sm text-slate-500">{{ $hint }}</p>
    @endif
</div>
