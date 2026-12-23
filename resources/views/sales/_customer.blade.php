{{-- Client choisi ou créé sur place : à placer dans un composant Alpine qui contient customerBlock(). --}}
<section class="rounded-field border border-slate-200 bg-white p-4">
    <h2 class="mb-2 text-base font-semibold text-slate-900">Client</h2>
    <template x-if="customer">
        <div class="flex items-center justify-between gap-3">
            <div class="min-w-0">
                <p class="truncate text-sm font-medium text-slate-900" x-text="customer.name"></p>
                <p class="text-xs text-slate-500 tabular" x-text="customer.phone"></p>
                <input type="hidden" name="customer_id" :value="customer.id">
            </div>
            <button type="button" class="text-sm font-medium text-primary hover:underline" @click="customer = null">Changer</button>
        </div>
    </template>
    <div x-show="!customer">
        <label for="f-customer" class="field-label">Numéro ou nom</label>
        <input id="f-customer" x-model="customerQuery" @input="onCustomerQuery()" class="field-input" autocomplete="off" placeholder="07 07 12 34 56">
        <ul class="mt-2 divide-y divide-slate-100 rounded-field border border-slate-200" x-show="customerResults.length" x-cloak>
            <template x-for="c in customerResults" :key="c.id">
                <li><button type="button" class="flex w-full items-center justify-between gap-3 px-3 py-3 text-left hover:bg-slate-50" @click="pickCustomer(c)">
                    <span class="truncate text-sm font-medium text-slate-900" x-text="c.name"></span>
                    <span class="text-xs text-slate-500 tabular" x-text="c.phone_formatted"></span>
                </button></li>
            </template>
        </ul>
        <button type="button" class="mt-3 text-sm font-semibold text-primary hover:underline" x-show="!creating" @click="creating = true">Nouveau client</button>
        <div class="mt-3 space-y-3" x-show="creating" x-cloak>
            <div>
                <label for="nc-name" class="field-label">Nom</label>
                <input id="nc-name" x-model="newCustomer.name" class="field-input" autocomplete="off" maxlength="120">
                <p class="field-error" x-show="newCustomerErrors.name" x-text="newCustomerErrors.name?.[0]"></p>
            </div>
            <div>
                <label for="nc-phone" class="field-label">Téléphone</label>
                <input id="nc-phone" x-model="newCustomer.phone" class="field-input tabular" inputmode="tel" autocomplete="off">
                <p class="field-error" x-show="newCustomerErrors.phone" x-text="newCustomerErrors.phone?.[0]"></p>
            </div>
            <div>
                <label for="nc-address" class="field-label">Adresse <span class="font-normal text-slate-500">(facultatif)</span></label>
                <input id="nc-address" x-model="newCustomer.address" class="field-input" autocomplete="off" maxlength="255">
            </div>
            <div class="flex gap-3">
                <button type="button" class="btn-primary" @click="createCustomer()">Créer le client</button>
                <button type="button" class="btn-secondary" @click="creating = false">Annuler</button>
            </div>
        </div>
    </div>
    <p class="field-error" x-show="err('customer_id')" x-text="err('customer_id')"></p>
</section>
