<x-layouts.app title="Comptage">
    <x-page-header title="Comptage" :back="route('inventaires.index')"
                   :subtitle="$inventory->shop->displayName().' · ouvert le '.$inventory->created_at->format('d/m/Y à H:i')" />

    <script type="application/json" id="inventory-config">{!! json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>

    <div x-data="inventoryCount(JSON.parse(document.getElementById('inventory-config').textContent))">
        <p class="mb-4 text-sm text-slate-600">Chaque saisie est enregistrée tout de suite : vous pouvez reprendre plus tard.</p>
        <p role="alert" class="mb-4 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" x-show="offline" x-cloak>
            Connexion perdue : la dernière saisie n'est pas enregistrée. Réessayez.
        </p>

        <section class="mb-6 rounded-field border border-slate-200 bg-white p-4">
            <h2 class="mb-3 flex items-baseline justify-between text-base font-semibold text-slate-900">
                <span>Téléphones et tablettes</span>
                <span class="text-sm font-normal text-slate-500" x-text="scans.length + (scans.length > 1 ? ' lus' : ' lu')"></span>
            </h2>
            <label for="f-imei" class="field-label">IMEI</label>
            <div class="flex gap-2">
                <input id="f-imei" x-ref="imei" x-model="entry" class="field-input tabular" inputmode="numeric" maxlength="20" autocomplete="off"
                       placeholder="15 chiffres" @keydown.enter.prevent="addScan()">
                <button type="button" class="btn-secondary shrink-0" @click="addScan()" :disabled="busy"><x-icon name="plus" /> Ajouter</button>
            </div>
            <p class="field-error" x-show="entryError" x-text="entryError"></p>
            <ul class="mt-3 divide-y divide-slate-100" x-show="scans.length">
                <template x-for="scan in scans" :key="scan.imei">
                    <li class="flex items-center gap-3 py-2">
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium text-slate-900" x-text="scan.label ?? 'IMEI inconnu dans cette boutique'"></p>
                            <p class="text-xs text-slate-500 tabular" x-text="'IMEI ' + scan.imei"></p>
                        </div>
                        <button type="button" class="text-sm font-medium text-red-700 hover:underline" @click="removeScan(scan)">Retirer</button>
                    </li>
                </template>
            </ul>
        </section>

        <section class="mb-6 rounded-field border border-slate-200 bg-white p-4">
            <h2 class="mb-3 text-base font-semibold text-slate-900">Accessoires</h2>
            <ul class="divide-y divide-slate-100">
                <template x-for="line in [...accessories, ...extra]" :key="line.id">
                    <li class="flex items-center gap-3 py-2">
                        <label :for="'count-' + line.id" class="min-w-0 flex-1 truncate text-sm font-medium text-slate-900" x-text="line.label"></label>
                        <span class="text-xs text-green-700" x-show="line.saved">Enregistré</span>
                        <input :id="'count-' + line.id" type="number" min="0" step="1" inputmode="numeric" class="field-input w-24 tabular"
                               x-model="line.counted" @change="saveCount(line)" placeholder="—">
                    </li>
                </template>
            </ul>
            <div class="mt-3 flex gap-2" x-show="catalog.length">
                <label for="f-add" class="sr-only">Ajouter un accessoire absent de la liste</label>
                <select id="f-add" class="field-input" x-model="adding">
                    <option value="">Accessoire absent de la liste…</option>
                    <template x-for="a in catalog" :key="a.id"><option :value="String(a.id)" x-text="a.label"></option></template>
                </select>
                <button type="button" class="btn-secondary shrink-0" @click="addAccessory()">Ajouter</button>
            </div>
            <p class="mt-3 text-sm text-slate-500">Un accessoire laissé vide compte pour 0.</p>
            <p class="mt-1 text-sm text-slate-500">Ne comptez pas les articles mis de côté pour une vente en attente.</p>
        </section>

        <div class="flex flex-col gap-3 sm:flex-row">
            <a href="{{ route('inventaires.review', $inventory) }}" class="btn-primary">Voir les écarts</a>
            <form method="POST" action="{{ route('inventaires.cancel', $inventory) }}" onsubmit="return confirm('Annuler cet inventaire ? Le stock ne changera pas.')">
                @csrf @method('PATCH')
                <button class="btn-secondary w-full">Annuler l'inventaire</button>
            </form>
        </div>
    </div>
</x-layouts.app>
