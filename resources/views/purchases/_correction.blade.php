{{-- Correction de compte par le patron, avec le reste dû et l'avoir avant et après. --}}
<details class="mt-4 border-t border-slate-200 pt-4" @if ($errors->has('correction.*')) open @endif>
    <summary class="cursor-pointer text-sm font-semibold text-slate-900">Corriger le compte</summary>
    <script type="application/json" id="correction-config">{!! json_encode($correction, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>
    <form method="POST" action="{{ route('arrivages.correction', $purchase) }}" class="mt-3 space-y-4"
          x-data="supplierCorrectionForm(JSON.parse(document.getElementById('correction-config').textContent))" @submit="sending = true">
        @csrf
        <input type="hidden" name="correction[idempotency_key]" value="{{ old('correction.idempotency_key') ?: \Illuminate\Support\Str::uuid() }}">
        <p class="text-sm text-slate-600">Pour une erreur de saisie. Ni la caisse, ni le stock, ni le total facturé ne changent.</p>
        <div>
            <label for="f-correction-amount" class="field-label">Montant (+ on doit plus, − on doit moins)</label>
            <div class="relative">
                <input id="f-correction-amount" name="correction[amount]" type="number" step="1" x-model="amount" required autocomplete="off"
                       class="field-input tabular pr-16" @error('correction.amount') aria-invalid="true" aria-describedby="f-correction-amount-error" @enderror>
                <span class="pointer-events-none absolute inset-y-0 right-0 flex items-center pr-3 text-sm text-slate-500">FCFA</span>
            </div>
            @error('correction.amount')<p id="f-correction-amount-error" class="field-error">{{ $message }}</p>@enderror
        </div>
        <table class="w-full text-sm">
            <thead class="text-left text-xs text-slate-500">
                <tr><th class="py-1 font-medium"><span class="sr-only">Compte</span></th><th class="py-1 text-right font-medium">Avant</th><th class="py-1 text-right font-medium">Après</th></tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                <tr><th class="py-1.5 text-left font-normal text-slate-700">Reste dû</th><td class="py-1.5 text-right tabular" x-text="formatFcfa(due)"></td><td class="py-1.5 text-right font-medium tabular" x-text="tooLow ? '—' : formatFcfa(after.due)"></td></tr>
                <tr><th class="py-1.5 text-left font-normal text-slate-700">Avoir disponible</th><td class="py-1.5 text-right tabular" x-text="formatFcfa(credit)"></td><td class="py-1.5 text-right font-medium tabular" x-text="tooLow ? '—' : formatFcfa(after.credit)"></td></tr>
            </tbody>
        </table>
        <p class="text-sm text-slate-600" x-show="! tooLow && after.others > 0" x-cloak>L'excédent règle d'abord les autres factures : <span class="tabular" x-text="formatFcfa(after.others)"></span>.</p>
        <p class="text-sm text-amber-800" x-show="tooLow" x-cloak>La correction dépasse le montant de la facture (<span class="tabular" x-text="formatFcfa(value)"></span>).</p>
        <div>
            <label for="f-correction-reason" class="field-label">Motif</label>
            <input id="f-correction-reason" name="correction[reason]" value="{{ old('correction.reason') }}" maxlength="255" required autocomplete="off" class="field-input"
                   @error('correction.reason') aria-invalid="true" aria-describedby="f-correction-reason-error" @enderror>
            @error('correction.reason')<p id="f-correction-reason-error" class="field-error">{{ $message }}</p>@enderror
        </div>
        <button type="submit" class="btn-secondary w-full sm:w-auto" :disabled="sending">Enregistrer la correction</button>
    </form>
</details>
