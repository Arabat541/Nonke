{{-- Moyen (poche) et, pour le mobile money, référence de la transaction (obligatoire). --}}
@php $initial = old('bucket', 'especes'); @endphp
<div x-data="{ bucket: @js($initial) }" class="space-y-4">
    <div>
        <label for="f-bucket" class="field-label">Moyen</label>
        <select id="f-bucket" name="bucket" class="field-input" x-model="bucket" required>
            @foreach (\App\Enums\CashBucket::cases() as $bucket)
                <option value="{{ $bucket->value }}" @selected($initial === $bucket->value)>{{ $bucket->label() }}</option>
            @endforeach
        </select>
        @error('bucket')<p class="field-error">{{ $message }}</p>@enderror
    </div>
    <div x-show="bucket !== 'especes'" @if ($initial === 'especes' && ! $errors->has('reference')) x-cloak @endif>
        <label for="f-reference" class="field-label">Référence de la transaction</label>
        <input id="f-reference" name="reference" value="{{ old('reference') }}" maxlength="100" autocomplete="off"
               class="field-input tabular" x-bind:required="bucket !== 'especes'"
               @error('reference') aria-invalid="true" aria-describedby="f-reference-error" @enderror>
        @error('reference')<p id="f-reference-error" class="field-error">{{ $message }}</p>@enderror
    </div>
</div>
