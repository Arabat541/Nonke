@props(['name', 'label', 'value' => null, 'unit' => null, 'hint' => null, 'required' => true, 'model' => null])
@php $id = 'f-'.$name; $err = $errors->first($name); $current = old($name, $value); @endphp
<div {{ $attributes->only('class') }}>
    <label for="{{ $id }}" class="field-label">{{ $label }}</label>
    <div class="relative">
        <input id="{{ $id }}" name="{{ $name }}" type="number" inputmode="numeric" step="1" min="0"
               value="{{ is_scalar($current) ? $current : '' }}" @if ($required) required @endif
               @if ($model) x-model.number="{{ $model }}" @endif
               {{ $attributes->except('class')->merge(['class' => 'field-input tabular'.($unit ? ' pr-16' : '')]) }}
               @if ($err) aria-invalid="true" aria-describedby="{{ $id }}-error" @elseif ($hint) aria-describedby="{{ $id }}-hint" @endif>
        @if ($unit)
            <span class="pointer-events-none absolute inset-y-0 right-0 flex items-center pr-3 text-sm text-slate-500">{{ $unit }}</span>
        @endif
    </div>
    @if ($err)
        <p id="{{ $id }}-error" class="field-error">{{ $err }}</p>
    @elseif ($hint)
        <p id="{{ $id }}-hint" class="mt-1.5 text-sm text-slate-500">{{ $hint }}</p>
    @endif
</div>
