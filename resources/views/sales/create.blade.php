<x-layouts.app title="Nouvelle vente">
    <x-page-header title="Nouvelle vente" :back="route('ventes.index')" />

    @if ($needsShop)
        <div class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center">
            <p class="text-sm font-medium text-slate-900">Choisissez la boutique où se fait la vente.</p>
            <p class="mt-1 text-sm text-slate-600">Utilisez le sélecteur en haut de l'écran : une vente se fait toujours dans une seule boutique.</p>
        </div>
    @else
        @if ($inventoryOpen)
            <div role="status" class="mb-4 rounded-field border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-900">
                Un inventaire est en cours : la vente sera prise en compte à la validation.
            </div>
        @endif

        <script type="application/json" id="sale-config">{!! json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>

        <form method="POST" action="{{ route('ventes.store') }}" novalidate
              x-data="saleCart(JSON.parse(document.getElementById('sale-config').textContent))" @submit="sending = true">
            @csrf
            <input type="hidden" name="idempotency_key" :value="idempotencyKey">

            <div x-show="restored" x-cloak class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-field border border-slate-200 bg-white px-4 py-3 text-sm text-slate-700">
                <span>Vente reprise là où vous l'aviez laissée.</span>
                <button type="button" class="font-semibold text-primary hover:underline" @click="clearDraft()">Tout effacer</button>
            </div>
            @foreach (['shop', 'sale'] as $key)
                @error($key)<div role="alert" class="mb-4 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>@enderror
            @endforeach

            {{-- Articles --}}
            <section class="rounded-field border border-slate-200 bg-white p-4">
                <label for="f-query" class="field-label">IMEI ou nom d'article</label>
                <input id="f-query" x-ref="query" x-model="query" @input="onQuery()" class="field-input" autocomplete="off" inputmode="search" placeholder="15 chiffres ou « coque »…">
                <p class="mt-1.5 text-sm text-slate-500" x-show="searchNote" x-text="searchNote"></p>
                <ul class="mt-2 divide-y divide-slate-100 rounded-field border border-slate-200" x-show="results.length" x-cloak>
                    <template x-for="r in results" :key="r.type + r.id">
                        <li>
                            <button type="button" class="flex w-full items-center gap-3 px-3 py-3 text-left hover:bg-slate-50" @click="add(r)">
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-sm font-medium text-slate-900" x-text="r.label"></span>
                                    <span class="block text-xs text-slate-500 tabular" x-text="r.imei ? 'IMEI ' + r.imei : r.quantity + ' en stock'"></span>
                                </span>
                                <span class="text-sm tabular text-slate-900" x-text="formatFcfa(r.sale_price)"></span>
                            </button>
                        </li>
                    </template>
                </ul>
            </section>

            {{-- Panier --}}
            <section class="mt-4">
                <h2 class="mb-2 text-base font-semibold text-slate-900">Panier</h2>
                <p class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-6 text-center text-sm text-slate-600" x-show="!items.length">Aucun article pour l'instant.</p>
                <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white" x-show="items.length" x-cloak>
                    <template x-for="item in items" :key="item.key">
                        <li class="px-4 py-3">
                            <div class="flex items-start gap-3">
                                <div class="min-w-0 flex-1">
                                    <p class="truncate text-sm font-medium text-slate-900" x-text="item.label"></p>
                                    <p class="text-xs text-slate-500 tabular" x-text="item.imei ? 'IMEI ' + item.imei : formatFcfa(item.price) + ' l\'unité'"></p>
                                </div>
                                <p class="text-sm font-medium tabular text-slate-900" x-text="formatFcfa(item.price * (parseInt(item.quantity, 10) || 0))"></p>
                            </div>
                            <div class="mt-2 flex items-center justify-between gap-3">
                                <template x-if="item.type === 'product'">
                                    <div class="flex items-center gap-2">
                                        <label :for="'qty-' + item.key" class="text-sm text-slate-600">Quantité</label>
                                        <input :id="'qty-' + item.key" type="number" min="1" :max="item.max" step="1" inputmode="numeric" class="field-input h-10 w-24 tabular" x-model="item.quantity">
                                    </div>
                                </template>
                                <span x-show="item.type === 'device'"></span>
                                <button type="button" class="text-sm font-medium text-red-700 hover:underline" @click="remove(item)">Retirer</button>
                            </div>
                            <p class="field-error" x-show="lineError(item)" x-text="lineError(item)"></p>
                        </li>
                    </template>
                </ul>
                <p class="field-error" x-show="err('imeis')" x-text="err('imeis')"></p>

                <template x-for="(item, i) in devices" :key="'d' + item.key">
                    <input type="hidden" :name="`imeis[${i}]`" :value="item.imei">
                </template>
                <template x-for="(item, i) in accessories" :key="'a' + item.key">
                    <span>
                        <input type="hidden" :name="`accessories[${i}][product_id]`" :value="item.id">
                        <input type="hidden" :name="`accessories[${i}][quantity]`" :value="item.quantity">
                    </span>
                </template>
            </section>

            {{-- Client --}}
            <section class="mt-6 rounded-field border border-slate-200 bg-white p-4">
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

            {{-- Garantie et remise --}}
            <section class="mt-4 grid gap-4 rounded-field border border-slate-200 bg-white p-4 sm:grid-cols-2">
                <div>
                    <label for="f-warranty" class="field-label">Garantie (jours)</label>
                    <input id="f-warranty" name="warranty_days" type="number" min="0" step="1" inputmode="numeric" class="field-input tabular" x-model="warranty">
                    <p class="field-error" x-show="err('warranty_days')" x-text="err('warranty_days')"></p>
                </div>
                @if ($config['canDiscount'])
                    <div>
                        <label for="f-discount" class="field-label">Remise (FCFA)</label>
                        <input id="f-discount" name="discount" type="number" min="0" step="1" inputmode="numeric" class="field-input tabular" x-model="discount">
                        <p class="mt-1.5 text-sm text-slate-500 tabular" x-show="discountValue > 0" x-text="percent + ' % du total'"></p>
                        <p class="mt-1.5 text-sm font-medium text-amber-800" x-show="needsValidation">Au-dessus du plafond : validation nécessaire.</p>
                        <p class="field-error" x-show="err('discount')" x-text="err('discount')"></p>
                    </div>
                @else
                    <input type="hidden" name="discount" value="0">
                @endif
            </section>

            {{-- Total et paiement --}}
            <section class="mt-4 rounded-field border border-slate-200 bg-white p-4">
                <dl class="space-y-1 text-sm">
                    <div class="flex justify-between" x-show="discountValue > 0"><dt class="text-slate-500">Sous-total</dt><dd class="tabular text-slate-900" x-text="formatFcfa(subtotal)"></dd></div>
                    <div class="flex justify-between" x-show="discountValue > 0"><dt class="text-slate-500">Remise</dt><dd class="tabular text-slate-900" x-text="'− ' + formatFcfa(discountValue)"></dd></div>
                    <div class="flex justify-between text-base font-semibold"><dt class="text-slate-900">Total</dt><dd class="tabular text-slate-900" x-text="formatFcfa(total)"></dd></div>
                </dl>
                <div class="mt-4" x-show="!needsValidation && total > 0" x-cloak>
                    <h2 class="mb-2 text-base font-semibold text-slate-900">Paiement</h2>
                    <template x-if="!needsValidation && total > 0">
                        <div>@include('sales._payments')</div>
                    </template>
                </div>
                <p class="mt-3 text-sm text-slate-600" x-show="needsValidation" x-cloak>Les articles sont mis de côté en attendant la décision du gérant ou du patron.</p>
            </section>

            <div class="sticky bottom-16 mt-6 flex gap-3 border-t border-slate-200 bg-slate-50 py-3 lg:static lg:border-0 lg:bg-transparent">
                <button type="submit" class="btn-primary flex-1 sm:flex-none" :disabled="sending || !items.length">
                    <span x-text="sending ? 'Envoi…' : (needsValidation ? 'Envoyer pour validation' : 'Encaisser')">Encaisser</span>
                </button>
            </div>
        </form>
    @endif
</x-layouts.app>
