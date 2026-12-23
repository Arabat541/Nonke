<x-layouts.app title="Ajustement de caisse">
    <x-page-header title="Ajustement de caisse" :back="route('caisse.index')" subtitle="Corrige un solde : montant positif pour ajouter, négatif pour retirer." />

    @if ($needsShop)
        @include('cash._needs-shop')
    @else
        @include('cash._errors')
        <form method="POST" action="{{ route('caisse.adjust.store') }}" class="space-y-4 rounded-field border border-slate-200 bg-white p-4" x-data="{ sending: false }" @submit="sending = true">
            @csrf
            @include('cash._idempotency')
            <div>
                <label for="f-place" class="field-label">Lieu</label>
                <select id="f-place" name="place" class="field-input" required>
                    @foreach (\App\Enums\CashPlace::cases() as $place)
                        <option value="{{ $place->value }}" @selected(old('place', 'tiroir') === $place->value)>{{ $place->label() }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="f-bucket" class="field-label">Moyen</label>
                <select id="f-bucket" name="bucket" class="field-input" required>
                    @foreach (\App\Enums\CashBucket::cases() as $bucket)
                        <option value="{{ $bucket->value }}" @selected(old('bucket', 'especes') === $bucket->value)>{{ $bucket->label() }}</option>
                    @endforeach
                </select>
                @error('bucket')<p class="field-error">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="f-amount" class="field-label">Montant (+ ou −)</label>
                <div class="relative">
                    <input id="f-amount" name="amount" type="number" step="1" inputmode="numeric" value="{{ old('amount') }}" required
                           class="field-input tabular pr-16" @error('amount') aria-invalid="true" aria-describedby="f-amount-error" @enderror>
                    <span class="pointer-events-none absolute inset-y-0 right-0 flex items-center pr-3 text-sm text-slate-500">FCFA</span>
                </div>
                @error('amount')<p id="f-amount-error" class="field-error">{{ $message }}</p>@enderror
            </div>
            <x-field name="reason" label="Motif" maxlength="255" :required="true" autocomplete="off" />
            <button type="submit" class="btn-primary w-full sm:w-auto" :disabled="sending">Enregistrer l'ajustement</button>
        </form>
    @endif
</x-layouts.app>
