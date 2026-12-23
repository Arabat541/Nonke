<x-layouts.app title="Approuver la dépense">
    <x-page-header title="Approuver la dépense" :back="route('caisse.index')"
                   :subtitle="$expense->label.' · échéance du '.$expense->next_due_on->format('d/m/Y')" />
    @include('cash._errors')
    @error('expense')<div role="alert" class="mb-4 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>@enderror
    <form method="POST" action="{{ route('depenses.approve.store', $expense->id) }}" class="space-y-4 rounded-field border border-slate-200 bg-white p-4" x-data="{ sending: false }" @submit="sending = true">
        @csrf
        <input type="hidden" name="due_on" value="{{ $expense->next_due_on->toDateString() }}">
        <div>
            <label for="f-place" class="field-label">Payée depuis</label>
            <select id="f-place" name="place" class="field-input" required>
                @foreach ($places as $place)
                    <option value="{{ $place->value }}" @selected(old('place', 'tiroir') === $place->value)>{{ $place->label() }}</option>
                @endforeach
            </select>
        </div>
        @include('cash._entry')
        <x-number-field name="amount" label="Montant" unit="FCFA" :value="$expense->planned_amount" :readonly="$amountLocked"
                        :hint="$amountLocked ? 'Le gérant approuve au montant prévu. Pour un autre montant, demandez au patron.' : null" />
        <button type="submit" class="btn-primary w-full sm:w-auto" :disabled="sending">Approuver la dépense</button>
    </form>
</x-layouts.app>
