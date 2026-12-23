<x-layouts.app title="Nouveau retour">
    <x-page-header title="Nouveau retour" :back="route('retours-fournisseur.index')" subtitle="Les articles sortent du stock dès l'envoi. Un retour = un seul fournisseur." />

    <script type="application/json" id="return-config">{!! json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>

    <form method="POST" action="{{ route('retours-fournisseur.store') }}" novalidate
          x-data="supplierReturnForm(JSON.parse(document.getElementById('return-config').textContent))" @submit="sending = true">
        @csrf
        <input type="hidden" name="idempotency_key" :value="idempotencyKey">
        {{-- Les listes se bloquent dès qu'un article est ajouté : les valeurs partent d'ici. --}}
        @if ($config['choosesShop'])<input type="hidden" name="shop_id" :value="header.shop_id">@endif
        <input type="hidden" name="supplier_id" :value="header.supplier_id">

        <div x-show="restored" x-cloak class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-field border border-slate-200 bg-white px-4 py-3 text-sm text-slate-700">
            <span>Brouillon repris là où vous l'aviez laissé.</span>
            <button type="button" class="font-semibold text-primary hover:underline" @click="clearDraft()">Tout effacer</button>
        </div>
        @foreach (['shop', 'imeis', 'accessories', 'idempotency_key'] as $key)
            @error($key)<div role="alert" class="mb-4 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>@enderror
        @endforeach

        <fieldset class="rounded-field border border-slate-200 bg-white p-4 sm:p-5">
            <legend class="px-1 text-sm font-semibold text-slate-900">Retour</legend>
            <div class="grid gap-4 sm:grid-cols-2">
                @if ($config['choosesShop'])
                    <div>
                        <label for="f-shop" class="field-label">Boutique qui renvoie</label>
                        <select id="f-shop" class="field-input disabled:bg-slate-50 disabled:text-slate-700" x-model="header.shop_id" :disabled="checking || (count > 0 && header.shop_id !== '')">
                            <option value="">Choisir…</option>
                            @foreach ($shops as $shop)<option value="{{ $shop->id }}">{{ $shop->displayName() }}</option>@endforeach
                        </select>
                        @error('shop_id')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                @endif
                <div>
                    <label for="f-supplier" class="field-label">Fournisseur</label>
                    <select id="f-supplier" class="field-input disabled:bg-slate-50 disabled:text-slate-700" x-model="header.supplier_id" :disabled="checking || (count > 0 && header.supplier_id !== '')">
                        <option value="">Trouvé par l'IMEI, ou à choisir…</option>
                        @foreach ($suppliers as $supplier)<option value="{{ $supplier->id }}">{{ $supplier->name }}</option>@endforeach
                    </select>
                    @error('supplier_id')<p class="field-error">{{ $message }}</p>@enderror
                    <p class="mt-1.5 text-sm text-slate-500" x-show="count > 0 && header.supplier_id !== ''" x-cloak>Pour en changer, retirez d'abord les articles.</p>
                </div>
                <div class="sm:col-span-2">
                    <label for="f-reason" class="field-label">Motif</label>
                    <input id="f-reason" name="reason" class="field-input" x-model="header.reason" maxlength="255" placeholder="Ex. écran défectueux" autocomplete="off" required>
                    @error('reason')<p class="field-error">{{ $message }}</p>@enderror
                </div>
            </div>
        </fieldset>

        <section class="mt-6">
            <h2 class="mb-3 text-base font-semibold text-slate-900">Téléphones et tablettes</h2>
            <div class="rounded-field border border-slate-200 bg-white p-4">
                <label for="f-imei" class="field-label">IMEI</label>
                <div class="flex gap-2">
                    <input id="f-imei" x-model="entry" class="field-input tabular min-w-0" inputmode="numeric" maxlength="20" autocomplete="off"
                           @keydown.enter.prevent="addDevice()" :readonly="checking" placeholder="15 chiffres">
                    <button type="button" class="btn-secondary shrink-0" @click="addDevice()" :disabled="checking"><x-icon name="plus" /> Ajouter</button>
                </div>
                <p class="field-error" role="alert" x-show="entryError" x-text="entryError"></p>

                <ul class="mt-3 divide-y divide-slate-100" x-show="devices.length">
                    <template x-for="(line, i) in devices" :key="line.imei">
                        <li class="flex items-center gap-3 py-2">
                            <input type="hidden" :name="`imeis[${i}]`" :value="line.imei">
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-medium text-slate-900" x-text="line.model ?? 'IMEI ' + line.imei"></p>
                                <p class="text-xs text-slate-500 tabular" x-show="line.model" x-text="'IMEI ' + line.imei"></p>
                                <p class="text-xs" :class="line.warning ? 'text-amber-800' : 'text-slate-500'" x-show="line.warranty" x-text="line.warranty"></p>
                                <p class="field-error" x-show="line.error" x-text="line.error"></p>
                            </div>
                            <button type="button" class="min-h-10 text-sm font-medium text-red-700 hover:underline" @click="devices.splice(i, 1)">Retirer</button>
                        </li>
                    </template>
                </ul>
            </div>
        </section>

        <section class="mt-6">
            <h2 class="mb-3 text-base font-semibold text-slate-900">Accessoires</h2>
            <div class="rounded-field border border-slate-200 bg-white p-4">
                <ul class="mb-4 divide-y divide-slate-100" x-show="accessories.length">
                    <template x-for="(line, i) in accessories" :key="optionKey(line)">
                        <li class="py-3 first:pt-0">
                            <input type="hidden" :name="`accessories[${i}][purchase_id]`" :value="line.purchase_id">
                            <input type="hidden" :name="`accessories[${i}][product_id]`" :value="line.product_id">
                            <input type="hidden" :name="`accessories[${i}][label]`" :value="line.label">
                            <p class="text-sm font-medium text-slate-900" x-text="line.label"></p>
                            <p class="text-xs text-amber-800" x-show="line.warning" x-text="line.warning"></p>
                            <div class="mt-2 flex items-end gap-3">
                                <div class="w-28">
                                    <label :for="'qty-' + i" class="field-label">Quantité</label>
                                    <input :id="'qty-' + i" :name="`accessories[${i}][quantity]`" type="number" min="1" step="1" inputmode="numeric" class="field-input tabular" x-model="line.quantity" required>
                                </div>
                                <p class="flex h-12 flex-1 items-center text-sm text-slate-500" x-text="available(line) === null ? '' : 'sur ' + available(line)"></p>
                                <button type="button" class="min-h-12 text-sm font-medium text-red-700 hover:underline" @click="accessories.splice(i, 1)">Retirer</button>
                            </div>
                            <p class="field-error" x-show="line.error" x-text="line.error"></p>
                        </li>
                    </template>
                </ul>

                <p class="text-sm text-slate-500" x-show="!header.supplier_id || !header.shop_id">Choisissez d'abord {{ $config['choosesShop'] ? 'la boutique et le fournisseur' : 'le fournisseur' }}.</p>
                <p class="text-sm text-slate-500" x-show="optionsLoading" x-cloak>Recherche des accessoires…</p>
                <p class="text-sm text-slate-600" x-show="optionsFailed" x-cloak>Liste indisponible. <button type="button" class="font-semibold text-primary hover:underline" @click="loadOptions()">Réessayer</button></p>
                <p class="text-sm text-slate-500" x-show="header.supplier_id && header.shop_id && !optionsLoading && !optionsFailed && !options.length" x-cloak>Aucun accessoire de ce fournisseur à renvoyer.</p>
                <div x-show="options.length" x-cloak>
                    <label for="f-accessory" class="field-label">Accessoire et facture</label>
                    <select id="f-accessory" class="field-input" x-model="picked">
                        <option value="">Choisir…</option>
                        <template x-for="option in options" :key="optionKey(option)">
                            <option :value="optionKey(option)" x-text="`${option.label} (${option.available} à renvoyer)`"></option>
                        </template>
                    </select>
                    <p class="field-error" x-show="pickedError" x-text="pickedError"></p>
                    <button type="button" class="btn-secondary mt-3 w-full" @click="addAccessory()" :disabled="!picked"><x-icon name="plus" /> Ajouter l'accessoire</button>
                </div>
            </div>
        </section>

        <div class="sticky bottom-16 mt-6 flex gap-3 border-t border-slate-200 bg-slate-50 py-3 lg:static lg:border-0 lg:bg-transparent">
            <button type="submit" class="btn-primary flex-1 sm:flex-none" :disabled="sending || checking || !count">
                <span x-text="sending ? 'Envoi…' : 'Envoyer au fournisseur'">Envoyer au fournisseur</span>
            </button>
        </div>
    </form>
</x-layouts.app>
