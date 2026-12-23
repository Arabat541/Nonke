<x-layouts.app title="Nouvelle dépense">
    <x-page-header title="Nouvelle dépense" :back="route('caisse.index')" />

    @if ($needsShop)
        @include('cash._needs-shop')
    @else
        @include('cash._errors')
        <form method="POST" action="{{ route('caisse.expense.store') }}" class="space-y-4 rounded-field border border-slate-200 bg-white p-4" x-data="{ sending: false }" @submit="sending = true">
            @csrf
            @include('cash._idempotency')
            <div>
                <label for="f-place" class="field-label">Payée depuis</label>
                <select id="f-place" name="place" class="field-input" required>
                    @foreach ($places as $place)
                        <option value="{{ $place->value }}" @selected(old('place', 'tiroir') === $place->value)>{{ $place->label() }}</option>
                    @endforeach
                </select>
            </div>
            @include('cash._entry')
            <x-number-field name="amount" label="Montant" unit="FCFA" />
            <x-field name="reason" label="Motif" maxlength="255" :required="true" autocomplete="off" />
            <button type="submit" class="btn-primary w-full sm:w-auto" :disabled="sending">Enregistrer la dépense</button>
        </form>
    @endif
</x-layouts.app>
