<x-layouts.app title="Déductions du troc">
    <x-page-header title="Déductions du troc" :back="route('reglages.edit')" subtitle="Montant retiré de la valeur de départ pour chaque défaut. Un troc déjà fait ne change pas." />

    <form method="POST" action="{{ route('reglages.deductions.update') }}" x-data="{ envoi: false }" @submit="envoi = true">
        @csrf @method('PUT')
        <div class="space-y-6">
            @foreach (\App\Support\TradeInForm::GROUPS as $group => $points)
                <fieldset class="rounded-field border border-slate-200 bg-white p-4 sm:p-5">
                    <legend class="px-1 text-sm font-semibold text-slate-900">{{ $group }}</legend>
                    <div class="space-y-5">
                        @foreach ($points as $point => $label)
                            <div>
                                <p class="mb-2 text-sm font-medium text-slate-900">{{ $label }}</p>
                                <div class="grid grid-cols-2 gap-3">
                                    @foreach (\App\Models\DeductionRule::DEFECTS as $answer)
                                        @php $key = "amounts.$point.$answer"; $id = "f-$point-$answer"; @endphp
                                        <div>
                                            <label for="{{ $id }}" class="field-label">{{ \App\Support\TradeInForm::answers($point)[$answer] }}</label>
                                            <div class="relative">
                                                <input id="{{ $id }}" name="amounts[{{ $point }}][{{ $answer }}]" type="number" min="0" step="1" inputmode="numeric" required
                                                       value="{{ old($key, $amounts[$point][$answer]) }}" class="field-input tabular pr-16" @error($key) aria-invalid="true" aria-describedby="{{ $id }}-error" @enderror>
                                                <span class="pointer-events-none absolute inset-y-0 right-0 flex items-center pr-3 text-sm text-slate-500">FCFA</span>
                                            </div>
                                            @error($key)<p id="{{ $id }}-error" class="field-error">{{ $message }}</p>@enderror
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
                    </div>
                </fieldset>
            @endforeach
        </div>
        <div class="sticky bottom-16 mt-6 flex gap-3 border-t border-slate-200 bg-slate-50 py-3 lg:static lg:border-0 lg:bg-transparent">
            <button type="submit" class="btn-primary flex-1 sm:flex-none" :disabled="envoi">Enregistrer</button>
        </div>
    </form>
</x-layouts.app>
