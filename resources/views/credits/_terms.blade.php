{{-- Remise, garantie, acompte et échéancier : à placer dans un composant Alpine qui contient termsBlock(). --}}
<section class="rounded-field border border-slate-200 bg-white p-4">
    <div class="flex items-baseline justify-between gap-3">
        <span class="text-sm text-slate-600">Prix des articles</span>
        <span class="text-base font-semibold tabular text-slate-900" x-text="formatFcfa(subtotal)"></span>
    </div>
    <div class="mt-4 grid gap-4 sm:grid-cols-2">
        <div>
            <label for="f-discount" class="field-label">Remise (FCFA)</label>
            <input id="f-discount" name="discount" type="number" min="0" step="1" inputmode="numeric" class="field-input tabular read-only:bg-slate-100" x-model="terms.discount" :readonly="!canDiscount">
            <p class="mt-1.5 text-sm font-medium text-amber-800" x-show="needsValidation" x-cloak>Au-dessus du plafond : le gérant ou le patron devra valider avant le contrat.</p>
            <p class="field-error" x-show="err('discount')" x-text="err('discount')"></p>
        </div>
        <div>
            <label for="f-warranty" class="field-label">Garantie (jours)</label>
            <input id="f-warranty" name="warranty_days" type="number" min="0" step="1" inputmode="numeric" class="field-input tabular" x-model="terms.warranty">
            <p class="field-error" x-show="err('warranty_days')" x-text="err('warranty_days')"></p>
        </div>
    </div>
</section>

<section class="rounded-field border border-slate-200 bg-white p-4">
    <label for="f-deposit" class="field-label">Acompte (FCFA)</label>
    <input id="f-deposit" name="deposit" type="number" min="0" step="1" inputmode="numeric" class="field-input tabular" x-model="terms.deposit" @input="depositEdited = $event.target.value !== ''">
    <p class="mt-1.5 text-sm text-slate-500 tabular" x-text="`Minimum ${minPct} % : ${formatFcfa(minDeposit)}`"></p>
    <p class="field-error" x-show="err('deposit')" x-text="err('deposit')"></p>
    <div class="mt-4 flex items-baseline justify-between gap-3 border-t border-slate-100 pt-3">
        <span class="text-base font-semibold text-slate-900">Reste à payer</span>
        <span class="text-xl font-semibold tabular text-slate-900" x-text="formatFcfa(balance)"></span>
    </div>
</section>

<section class="rounded-field border border-slate-200 bg-white p-4">
    <h2 class="field-label">Rythme des paiements</h2>
    <input type="hidden" name="rhythm" :value="terms.rhythm">
    <div class="grid grid-cols-3 gap-2" role="group" aria-label="Rythme des paiements">
        @foreach (\App\Enums\CreditRhythm::cases() as $rhythm)
            <button type="button" @click="pickRhythm('{{ $rhythm->value }}')" :aria-pressed="terms.rhythm === '{{ $rhythm->value }}'"
                    class="h-12 cursor-pointer rounded-field border text-sm font-semibold"
                    :class="terms.rhythm === '{{ $rhythm->value }}' ? 'border-primary bg-primary text-white' : 'border-slate-300 bg-white text-slate-800 hover:bg-slate-50'">{{ ucfirst($rhythm->unit()) }}</button>
        @endforeach
    </div>
    <p class="field-error" x-show="err('rhythm')" x-text="err('rhythm')"></p>
    <div class="mt-4">
        <label for="f-amount" class="field-label" x-text="`Montant par ${units[terms.rhythm]} (FCFA)`">Montant par échéance (FCFA)</label>
        <input id="f-amount" name="installment_amount" type="number" min="1" step="1" inputmode="numeric" class="field-input tabular" x-model="terms.amount" @input="amountEdited = $event.target.value !== ''">
        <p class="mt-1.5 text-sm text-slate-500 tabular" x-text="`Minimum ${formatFcfa(minimum)}`"></p>
        <p class="field-error" x-show="err('installment_amount')" x-text="err('installment_amount')"></p>
    </div>
    <p class="mt-4 rounded-field bg-blue-50 px-3 py-3 text-sm font-medium text-blue-900 tabular" x-show="schedule" x-text="schedule"></p>
    <p class="field-error" x-show="termsError" x-text="termsError"></p>
</section>
