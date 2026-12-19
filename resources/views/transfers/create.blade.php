<x-layouts.app title="Nouveau transfert">
    <x-page-header title="Nouveau transfert" :back="route('transferts.index')" subtitle="Les articles partent dès l'envoi : ils ne se vendent plus jusqu'à leur réception." />

    <script type="application/json" id="transfer-config">{!! json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>

    <form method="POST" action="{{ route('transferts.store') }}" novalidate
          x-data="transferForm(JSON.parse(document.getElementById('transfer-config').textContent))" @submit="sending = true">
        @csrf
        <input type="hidden" name="idempotency_key" :value="idempotencyKey">

        <div x-show="restored" x-cloak class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-field border border-slate-200 bg-white px-4 py-3 text-sm text-slate-700">
            <span>Brouillon repris là où vous l'aviez laissé.</span>
            <button type="button" class="font-semibold text-primary hover:underline" @click="clearDraft()">Tout effacer</button>
        </div>
        @foreach (['shop', 'imeis'] as $key)
            @error($key)<div role="alert" class="mb-4 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>@enderror
        @endforeach

        <fieldset class="rounded-field border border-slate-200 bg-white p-4 sm:p-5">
            <legend class="px-1 text-sm font-semibold text-slate-900">Boutiques</legend>
            <div class="grid gap-4 sm:grid-cols-2">
                @if ($needsShop)
                    <div>
                        <label for="f-from" class="field-label">Boutique qui envoie</label>
                        <select id="f-from" name="from_shop_id" class="field-input" x-model="header.from_shop_id" required>
                            <option value="">Choisir…</option>
                            @foreach ($shops as $shop)<option value="{{ $shop->id }}">{{ $shop->displayName() }}</option>@endforeach
                        </select>
                        @error('from_shop_id')<p class="field-error">{{ $message }}</p>@enderror
                        <p class="mt-1.5 text-sm text-slate-500">Pour envoyer des accessoires, consultez d'abord cette boutique.</p>
                    </div>
                @endif
                <div>
                    <label for="f-to" class="field-label">Boutique qui reçoit</label>
                    <select id="f-to" name="to_shop_id" class="field-input" x-model="header.to_shop_id" required>
                        <option value="">Choisir…</option>
                        @foreach ($shops as $shop)
                            @if ($shop->id !== $fromId)<option value="{{ $shop->id }}">{{ $shop->displayName() }}</option>@endif
                        @endforeach
                    </select>
                    @error('to_shop_id')<p class="field-error">{{ $message }}</p>@enderror
                </div>
            </div>
        </fieldset>

        <section class="mt-6">
            <h2 class="mb-3 flex items-baseline justify-between text-base font-semibold text-slate-900">
                <span>Téléphones et tablettes</span>
                <span class="text-sm font-normal text-slate-500" x-text="imeis.length ? imeis.length + (imeis.length > 1 ? ' appareils' : ' appareil') : ''"></span>
            </h2>
            <div class="rounded-field border border-slate-200 bg-white p-4">
                <label for="f-imei" class="field-label">IMEI</label>
                <div class="flex gap-2">
                    <input id="f-imei" x-ref="entry" x-model="entry" class="field-input tabular" inputmode="numeric" maxlength="20" autocomplete="off"
                           @keydown.enter.prevent="addImei()" placeholder="15 chiffres">
                    <button type="button" class="btn-secondary shrink-0" @click="addImei()" :disabled="checking"><x-icon name="plus" /> Ajouter</button>
                </div>
                <p class="field-error" x-show="entryError" x-text="entryError"></p>

                <ul class="mt-3 divide-y divide-slate-100" x-show="imeis.length">
                    <template x-for="(line, i) in imeis" :key="line.imei">
                        <li class="flex items-center gap-3 py-2">
                            <input type="hidden" :name="`imeis[${i}]`" :value="line.imei">
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-medium text-slate-900" x-text="line.model ?? 'IMEI ' + line.imei"></p>
                                <p class="text-xs text-slate-500 tabular" x-text="line.model ? 'IMEI ' + line.imei + ' · ' + formatFcfa(line.sale_price) : ''"></p>
                                <p class="field-error" x-show="err(`imeis.${i}`)" x-text="err(`imeis.${i}`)"></p>
                            </div>
                            <button type="button" class="text-sm font-medium text-red-700 hover:underline" @click="removeImei(i)">Retirer</button>
                        </li>
                    </template>
                </ul>
            </div>
        </section>

        <section class="mt-6">
            <h2 class="mb-3 text-base font-semibold text-slate-900">Accessoires</h2>
            <template x-for="(line, i) in accessories" :key="i">
                <div class="mb-3 rounded-field border border-slate-200 bg-white p-4">
                    <div class="grid gap-3 sm:grid-cols-[1fr_8rem_auto] sm:items-end">
                        <div>
                            <label :for="'acc-' + i" class="field-label">Article</label>
                            <select :id="'acc-' + i" :name="`accessories[${i}][product_id]`" class="field-input" x-model="line.product_id" required>
                                <option value="">Choisir…</option>
                                <template x-for="p in products" :key="p.id">
                                    <option :value="String(p.id)" x-text="p.label + ' (' + p.available + ' en stock)'" :selected="String(p.id) === String(line.product_id)"></option>
                                </template>
                            </select>
                            <p class="field-error" x-show="err(`accessories.${i}.product_id`)" x-text="err(`accessories.${i}.product_id`)"></p>
                        </div>
                        <div>
                            <label :for="'qty-' + i" class="field-label">Quantité</label>
                            <input :id="'qty-' + i" :name="`accessories[${i}][quantity]`" type="number" min="1" :max="available(line)" step="1" inputmode="numeric" class="field-input tabular" x-model="line.quantity" required>
                            <p class="field-error" x-show="err(`accessories.${i}.quantity`)" x-text="err(`accessories.${i}.quantity`)"></p>
                        </div>
                        <button type="button" class="btn-secondary" @click="removeAccessory(i)">Retirer</button>
                    </div>
                </div>
            </template>
            <button type="button" class="btn-secondary w-full" @click="addAccessory()" x-show="products.length"><x-icon name="plus" /> Ajouter un accessoire</button>
            <p class="text-sm text-slate-500" x-show="!products.length">Aucun accessoire en stock à envoyer.</p>
        </section>

        <div class="mt-6">
            <label for="f-note" class="field-label">Note <span class="font-normal text-slate-500">(facultatif)</span></label>
            <input id="f-note" name="note" class="field-input" x-model="header.note" maxlength="500" placeholder="Ex. confié au car de 8 h" autocomplete="off">
        </div>

        <div class="sticky bottom-16 mt-6 flex gap-3 border-t border-slate-200 bg-slate-50 py-3 lg:static lg:border-0 lg:bg-transparent">
            <button type="submit" class="btn-primary flex-1 sm:flex-none" :disabled="sending || (!imeis.length && !accessories.length)">
                <span x-text="sending ? 'Envoi…' : 'Envoyer'">Envoyer</span>
            </button>
        </div>
    </form>
</x-layouts.app>
