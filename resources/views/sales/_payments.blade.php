{{-- Parts de paiement : à placer dans un composant Alpine qui fournit payments, total, remaining, err/partError. --}}
<div class="space-y-3">
    <template x-for="(part, i) in payments" :key="i">
        <div class="rounded-field bg-slate-50 p-3">
            <div class="grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
                <div>
                    <label :for="'pay-method-' + i" class="field-label">Moyen</label>
                    <select :id="'pay-method-' + i" :name="`payments[${i}][method]`" class="field-input" x-model="part.method">
                        @foreach (\App\Enums\PaymentMethod::cases() as $method)
                            <option value="{{ $method->value }}">{{ $method->label() }}</option>
                        @endforeach
                    </select>
                    <p class="field-error" x-show="partError(i, 'method')" x-text="partError(i, 'method')"></p>
                </div>
                <div>
                    <label :for="'pay-amount-' + i" class="field-label">Montant (FCFA)</label>
                    <input :id="'pay-amount-' + i" :name="`payments[${i}][amount]`" type="number" min="1" step="1" inputmode="numeric" class="field-input tabular" x-model="part.amount">
                    <p class="field-error" x-show="partError(i, 'amount')" x-text="partError(i, 'amount')"></p>
                </div>
                <button type="button" class="btn-secondary" x-show="payments.length > 1" @click="removePayment(i)">Retirer</button>
            </div>
            <template x-if="part.method === 'mobile_money'">
                <div class="mt-3 grid gap-3 sm:grid-cols-2">
                    <div>
                        <label :for="'pay-network-' + i" class="field-label">Réseau</label>
                        <select :id="'pay-network-' + i" :name="`payments[${i}][network]`" class="field-input" x-model="part.network">
                            <option value="">Choisir…</option>
                            @foreach (\App\Enums\MobileNetwork::cases() as $network)
                                <option value="{{ $network->value }}">{{ $network->label() }}</option>
                            @endforeach
                        </select>
                        <p class="field-error" x-show="partError(i, 'network')" x-text="partError(i, 'network')"></p>
                    </div>
                    <div>
                        <label :for="'pay-ref-' + i" class="field-label">Référence de la transaction</label>
                        <input :id="'pay-ref-' + i" :name="`payments[${i}][reference]`" class="field-input tabular" maxlength="100" autocomplete="off" x-model="part.reference">
                        <p class="field-error" x-show="partError(i, 'reference')" x-text="partError(i, 'reference')"></p>
                    </div>
                </div>
            </template>
        </div>
    </template>
    <p class="field-error" x-show="err('payments')" x-text="err('payments')"></p>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <button type="button" class="btn-secondary" @click="addPayment()"><x-icon name="plus" /> Ajouter un moyen</button>
        <p class="text-sm font-medium tabular" role="status" :class="remaining === 0 ? 'text-green-700' : 'text-amber-800'"
           x-text="remaining === 0 ? 'Compte juste' : (remaining > 0 ? 'Reste ' + formatFcfa(remaining) : 'Trop perçu ' + formatFcfa(-remaining))"></p>
    </div>
</div>
