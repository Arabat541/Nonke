<x-layouts.app title="Nouveau crédit">
    <x-page-header title="Nouveau crédit" :back="route('credits.index')" />
    @include('sales._tabs', ['active' => 'credit'])

    @if ($needsShop)
        <div class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center">
            <p class="text-sm font-medium text-slate-900">Choisissez la boutique où se fait le crédit.</p>
            <p class="mt-1 text-sm text-slate-600">Utilisez le sélecteur en haut de l'écran : un crédit se fait toujours dans une seule boutique.</p>
        </div>
    @else
        @if ($inventoryOpen)
            <div role="status" class="mb-4 rounded-field border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-900">
                Un inventaire est en cours : le crédit sera pris en compte à la validation.
            </div>
        @endif

        <script type="application/json" id="credit-config">{!! json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>

        <form method="POST" action="{{ route('credits.store') }}" novalidate
              x-data="creditForm(JSON.parse(document.getElementById('credit-config').textContent))" @submit="submit($event)">
            @csrf
            <input type="hidden" name="idempotency_key" :value="idempotencyKey">
            <input type="hidden" name="imei" :value="phone?.imei ?? ''">

            <div x-show="restored" x-cloak class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-field border border-slate-200 bg-white px-4 py-3 text-sm text-slate-700">
                <span>Crédit repris là où vous l'aviez laissé.</span>
                <button type="button" class="font-semibold text-primary hover:underline" @click="clearDraft()">Tout effacer</button>
            </div>
            @foreach (['shop', 'credit', 'idempotency_key'] as $key)
                @error($key)<div role="alert" class="mb-4 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>@enderror
            @endforeach

            <ol class="mb-4 grid grid-cols-4 gap-1" aria-label="Étapes">
                @foreach (['Article', 'Client', 'Échéancier', 'Vérification'] as $i => $label)
                    <li>
                        <button type="button" @click="go({{ $i + 1 }})" :aria-current="step === {{ $i + 1 }} ? 'step' : null"
                                class="w-full cursor-pointer border-t-4 pt-2 pb-1 text-left text-xs font-medium sm:px-1 sm:text-sm"
                                :class="step === {{ $i + 1 }} ? 'border-primary text-primary-dark' : (step > {{ $i + 1 }} ? 'border-primary/40 text-slate-700' : 'border-slate-200 text-slate-500')">
                            <span class="tabular">{{ $i + 1 }}</span> {{ $label }}
                        </button>
                    </li>
                @endforeach
            </ol>

            {{-- 1. Téléphone et accessoires --}}
            <div x-show="step === 1" class="space-y-4">
                <section class="rounded-field border border-slate-200 bg-white p-4">
                    <h2 class="mb-2 text-base font-semibold text-slate-900">Téléphone vendu à crédit</h2>
                    <template x-if="phone">
                        <div class="mb-4 flex items-center justify-between gap-3">
                            <div class="min-w-0">
                                <p class="truncate text-sm font-medium text-slate-900" x-text="phone.label"></p>
                                <p class="text-xs text-slate-500 tabular" x-text="'IMEI ' + phone.imei"></p>
                                <p class="mt-1 text-base font-semibold tabular text-slate-900" x-text="formatFcfa(phone.price)"></p>
                            </div>
                            <button type="button" class="text-sm font-medium text-primary hover:underline" @click="phone = null">Changer</button>
                        </div>
                    </template>
                    <template x-for="(a, i) in accessories" :key="a.id">
                        <div class="mb-3 flex items-end gap-3 border-t border-slate-100 pt-3">
                            <input type="hidden" :name="`accessories[${i}][product_id]`" :value="a.id">
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-medium text-slate-900" x-text="a.label"></p>
                                <p class="text-xs text-slate-500 tabular" x-text="formatFcfa(a.price)"></p>
                                <p class="field-error" x-show="err(`accessories.${i}.quantity`) ?? err(`accessories.${i}.product_id`)" x-text="err(`accessories.${i}.quantity`) ?? err(`accessories.${i}.product_id`)"></p>
                            </div>
                            <div class="w-20">
                                <label :for="'acc-' + i" class="field-label">Quantité</label>
                                <input :id="'acc-' + i" :name="`accessories[${i}][quantity]`" type="number" min="1" :max="a.max" step="1" inputmode="numeric" class="field-input tabular" x-model="a.quantity">
                            </div>
                            <button type="button" class="h-12 text-sm font-medium text-red-700 hover:underline" @click="accessories.splice(i, 1)">Retirer</button>
                        </div>
                    </template>
                    <label for="f-query" class="field-label" x-text="phone ? 'Ajouter un accessoire (facultatif)' : 'IMEI ou nom du modèle'">IMEI ou nom du modèle</label>
                    <input id="f-query" x-model="query" @input="onQuery()" @keydown.enter.prevent="search()" class="field-input" autocomplete="off" inputmode="search" :placeholder="phone ? 'Coque, chargeur…' : '15 chiffres ou « Galaxy »…'">
                    <p class="mt-1.5 text-sm text-slate-500" x-show="searchNote" x-text="searchNote"></p>
                    <ul class="mt-2 divide-y divide-slate-100 rounded-field border border-slate-200" x-show="results.length" x-cloak>
                        <template x-for="r in results" :key="r.type + r.id">
                            <li>
                                <button type="button" class="flex w-full items-center gap-3 px-3 py-3 text-left hover:bg-slate-50" @click="pick(r)">
                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate text-sm font-medium text-slate-900" x-text="r.label"></span>
                                        <span class="block text-xs text-slate-500 tabular" x-text="r.type === 'device' ? 'IMEI ' + r.imei : r.quantity + ' en stock'"></span>
                                    </span>
                                    <span class="text-sm tabular text-slate-900" x-text="formatFcfa(r.sale_price)"></span>
                                </button>
                            </li>
                        </template>
                    </ul>
                    <p class="field-error" x-show="err('imei')" x-text="err('imei')"></p>
                </section>
            </div>

            {{-- 2. Client, pièce d'identité et personne de référence --}}
            <div x-show="step === 2" x-cloak class="space-y-4">
                @include('sales._customer')
                <p class="field-error" x-show="statusError" x-text="statusError"></p>

                <template x-if="status">
                    <div class="space-y-4">
                        <div role="alert" x-show="late" class="rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                            <p class="font-semibold" x-text="status.late.here ? 'Ce client a une échéance en retard dans cette boutique.' : 'Ce client est en retard dans une autre boutique.'"></p>
                            <p class="mt-1">Un nouveau crédit demande l'accord du patron.</p>
                        </div>
                        <section class="rounded-field border border-slate-200 bg-white p-4">
                            <h2 class="mb-3 text-base font-semibold text-slate-900">Adresse et pièce d'identité</h2>
                            <p class="text-sm text-slate-900" x-show="status.address" x-text="status.address"></p>
                            <template x-if="!status.address">
                                <div>
                                    <label for="f-address" class="field-label">Adresse du client</label>
                                    <input id="f-address" name="address" class="field-input" maxlength="255" autocomplete="off" x-model="address" placeholder="Quartier, repère">
                                </div>
                            </template>
                            <div class="mt-4 border-t border-slate-100 pt-3" x-show="status.identity && !identityOpen">
                                <div class="flex items-start justify-between gap-3">
                                    <p class="text-sm text-slate-900 tabular" x-text="status.identity?.label"></p>
                                    <button type="button" class="shrink-0 text-sm font-medium text-primary hover:underline" @click="identityOpen = true">Remplacer</button>
                                </div>
                                <p class="mt-1 text-sm font-medium text-amber-800" x-show="status.identity?.expired">Cette pièce est expirée : demandez-en une autre si le client en a une.</p>
                            </div>
                            <div class="mt-4 space-y-4 border-t border-slate-100 pt-4" x-show="!status.identity || identityOpen">
                                <div class="grid gap-4 sm:grid-cols-2">
                                    <div>
                                        <label for="id-type" class="field-label">Type de pièce</label>
                                        <select id="id-type" class="field-input" x-model="identity.type">
                                            @foreach ($identityTypes as $type)<option value="{{ $type->value }}">{{ $type->label() }}</option>@endforeach
                                        </select>
                                        <p class="field-error" x-show="identityErrors.type" x-text="identityErrors.type?.[0]"></p>
                                    </div>
                                    <div>
                                        <label for="id-number" class="field-label">Numéro</label>
                                        <input id="id-number" class="field-input" maxlength="60" autocomplete="off" x-model="identity.number">
                                        <p class="field-error" x-show="identityErrors.number" x-text="identityErrors.number?.[0]"></p>
                                    </div>
                                    <div>
                                        <label for="id-issued" class="field-label">Délivrée le</label>
                                        <input id="id-issued" type="date" class="field-input" x-model="identity.issued_on">
                                        <p class="field-error" x-show="identityErrors.issued_on" x-text="identityErrors.issued_on?.[0]"></p>
                                    </div>
                                    <div>
                                        <label for="id-expires" class="field-label">Expire le</label>
                                        <input id="id-expires" type="date" class="field-input" x-model="identity.expires_on">
                                        <p class="field-error" x-show="identityErrors.expires_on" x-text="identityErrors.expires_on?.[0]"></p>
                                    </div>
                                </div>
                                <div>
                                    <label for="id-photo" class="field-label">Photo de la pièce</label>
                                    <input id="id-photo" type="file" accept="image/*" capture="environment" class="field-input py-2.5" @change="onIdentityPhoto($event)">
                                    <p class="mt-1.5 text-sm text-slate-500">Rendez la pièce au client tout de suite : la boutique ne garde que la photo.</p>
                                    <p class="field-error" x-show="identityErrors.photo" x-text="identityErrors.photo?.[0]"></p>
                                </div>
                                <div class="flex flex-wrap gap-3">
                                    <button type="button" class="btn-primary" :disabled="identityBusy" @click="saveIdentity()" x-text="identityBusy ? 'Envoi…' : 'Enregistrer la pièce'">Enregistrer la pièce</button>
                                    <button type="button" class="btn-secondary" x-show="status.identity" @click="identityOpen = false">Annuler</button>
                                </div>
                            </div>
                        </section>
                    </div>
                </template>
                @include('credits._reference')
            </div>

            {{-- 3. Acompte et échéancier --}}
            <div x-show="step === 3" x-cloak class="space-y-4">
                @include('credits._terms')
            </div>

            {{-- 4. Vérification --}}
            <div x-show="step === 4" x-cloak class="space-y-4">
                <section class="rounded-field border border-slate-200 bg-white p-4">
                    <dl class="space-y-2 text-sm">
                        @foreach ([
                            'Téléphone' => 'phone?.label', 'IMEI' => 'phone?.imei', 'Client' => 'customer?.name', 'Référence' => '`${terms.reference_name} (${terms.reference_link})`',
                            'Prix total' => 'formatFcfa(total)', 'Acompte à la signature' => 'formatFcfa(depositValue)',
                        ] as $label => $expression)
                            <div class="flex justify-between gap-3"><dt class="shrink-0 text-slate-600">{{ $label }}</dt><dd class="min-w-0 text-right font-medium tabular text-slate-900" x-text="{{ $expression }}"></dd></div>
                        @endforeach
                        <div class="flex justify-between gap-3 border-t border-slate-100 pt-2 text-base font-semibold"><dt class="text-slate-900">Reste à payer</dt><dd class="tabular text-slate-900" x-text="formatFcfa(balance)"></dd></div>
                    </dl>
                    <p class="mt-3 text-sm text-slate-700 tabular" x-text="schedule"></p>
                </section>
                @if ($isPatron)
                    <label class="flex items-start gap-3 rounded-field border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900" x-show="late">
                        <input type="checkbox" name="approve_late" value="1" class="mt-0.5 size-5" x-model="approveLate">
                        <span>J'accorde ce crédit malgré le retard de ce client.</span>
                    </label>
                @endif
                <p class="text-sm text-slate-600" x-text="needsValidation || (late && !approveLate)
                    ? 'Le téléphone est mis de côté. Le contrat s\'imprimera quand les accords nécessaires seront donnés.'
                    : 'Le téléphone est mis de côté et le contrat est prêt à imprimer. L\'acompte se paie à la signature : rien n\'est encaissé maintenant.'"></p>
            </div>

            <div class="sticky bottom-16 mt-6 flex flex-wrap gap-3 border-t border-slate-200 bg-slate-50 py-3 lg:static lg:border-0 lg:bg-transparent">
                {{-- Dans la barre fixe : visible où que soit la page. --}}
                <p role="alert" class="w-full rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" x-show="stepError" x-cloak x-text="stepError"></p>
                <button type="button" class="btn-secondary" x-show="step > 1" x-cloak @click="go(step - 1)">Retour</button>
                <button type="submit" class="btn-primary flex-1 sm:flex-none" :disabled="sending">
                    <span x-text="sending ? 'Envoi…' : (step < 4 ? 'Continuer' : (needsValidation || (late && !approveLate) ? 'Envoyer pour accord' : 'Préparer le contrat'))">Continuer</span>
                </button>
            </div>
        </form>
    @endif
</x-layouts.app>
