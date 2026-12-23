{{-- Un champ par poche. $key : counted | collected ; $buckets : list<CashBucket> ; $expected : montants attendus à afficher (facultatif). --}}
@php $expected ??= null; @endphp
@error($key)<p class="field-error mb-3">{{ $message }}</p>@enderror
<div class="grid gap-4 sm:grid-cols-2">
    @foreach ($buckets as $bucket)
        @php $name = $key.'['.$bucket->value.']'; $dot = $key.'.'.$bucket->value; $id = 'f-'.$key.'-'.$bucket->value; $err = $errors->first($dot); @endphp
        <div>
            <label for="{{ $id }}" class="field-label">
                {{ $bucket->label() }}@if ($bucket !== \App\Enums\CashBucket::Especes)<span class="font-normal text-slate-500"> (d'après le téléphone de la boutique)</span>@endif
            </label>
            <div class="relative">
                <input id="{{ $id }}" name="{{ $name }}" type="number" inputmode="numeric" step="1" min="0" required
                       value="{{ old($dot) }}" class="field-input tabular pr-16" autocomplete="off"
                       @if ($err) aria-invalid="true" aria-describedby="{{ $id }}-error" @endif>
                <span class="pointer-events-none absolute inset-y-0 right-0 flex items-center pr-3 text-sm text-slate-500">FCFA</span>
            </div>
            @if ($err)
                <p id="{{ $id }}-error" class="field-error">{{ $err }}</p>
            @elseif ($expected !== null)
                <p class="mt-1.5 text-sm text-slate-500 tabular">Attendu : {{ fcfa($expected[$bucket->value] ?? 0) }}</p>
            @endif
        </div>
    @endforeach
</div>
