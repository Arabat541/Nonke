@php $editing = $expense->exists; @endphp
<x-layouts.app :title="$editing ? 'Modifier la dépense' : 'Nouvelle dépense récurrente'">
    <x-page-header :title="$editing ? 'Modifier la dépense' : 'Nouvelle dépense récurrente'" :back="route('boutiques.edit', $shop)" :subtitle="$shop->displayName()" />
    <form method="POST" action="{{ $editing ? route('boutiques.depenses.update', [$shop, $expense->id]) : route('boutiques.depenses.store', $shop) }}"
          class="space-y-4 rounded-field border border-slate-200 bg-white p-4" x-data="{ sending: false }" @submit="sending = true">
        @csrf
        @if ($editing) @method('PUT') @endif
        <x-field name="label" label="Libellé" :value="$expense->label" required maxlength="150" autocomplete="off" hint="Exemple : Loyer, Électricité." />
        <x-number-field name="planned_amount" label="Montant prévu" unit="FCFA" :value="$expense->planned_amount" />
        <div>
            <label for="f-rhythm" class="field-label">Rythme</label>
            <select id="f-rhythm" name="rhythm" class="field-input" required>
                @foreach (\App\Enums\ExpenseRhythm::cases() as $rhythm)
                    <option value="{{ $rhythm->value }}" @selected(old('rhythm', $expense->rhythm?->value) === $rhythm->value)>{{ $rhythm->label() }}</option>
                @endforeach
            </select>
            @error('rhythm')<p class="field-error">{{ $message }}</p>@enderror
        </div>
        <x-field name="next_due_on" label="Prochaine échéance" type="date" :value="$expense->next_due_on?->toDateString()" required />
        <label class="flex min-h-11 cursor-pointer items-center gap-3 text-sm text-slate-700">
            <input type="checkbox" name="approvable_by_manager" value="1" class="size-5 shrink-0 accent-primary" @checked(old('approvable_by_manager', $expense->approvable_by_manager))>
            <span>Le gérant peut l'approuver (au montant prévu seulement)</span>
        </label>
        <label class="flex min-h-11 cursor-pointer items-center gap-3 text-sm text-slate-700">
            <input type="checkbox" name="active" value="1" class="size-5 shrink-0 accent-primary" @checked(old('active', $expense->active))>
            <span>Active</span>
        </label>
        <button type="submit" class="btn-primary w-full sm:w-auto" :disabled="sending">Enregistrer</button>
    </form>
</x-layouts.app>
