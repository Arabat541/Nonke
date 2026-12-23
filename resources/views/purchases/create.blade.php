<x-layouts.app title="Nouvelle facture fournisseur">
    <x-page-header title="Nouvelle facture fournisseur" :back="route('arrivages.index')" subtitle="Téléphones et accessoires reçus d'un fournisseur." />

    <script type="application/json" id="purchase-config">{!! json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>

    <form method="POST" action="{{ route('arrivages.store') }}" novalidate
          x-data="purchaseForm(JSON.parse(document.getElementById('purchase-config').textContent))"
          @submit="sending = true">
        @csrf
        <input type="hidden" name="idempotency_key" :value="idempotencyKey">

        <div x-show="restored" x-cloak class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-field border border-slate-200 bg-white px-4 py-3 text-sm text-slate-700">
            <span>Brouillon repris là où vous l'aviez laissé.</span>
            <button type="button" class="font-semibold text-primary hover:underline" @click="clearDraft()">Tout effacer</button>
        </div>

        @if ($errors->has('settlement.*'))
            <div role="alert" class="mb-4 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">Rien n'a été enregistré : voyez le règlement en bas du formulaire.</div>
        @endif

        @error('lines')<div role="alert" class="mb-4 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>@enderror

        {{-- En-tête de la facture --}}
        <fieldset class="rounded-field border border-slate-200 bg-white p-4 sm:p-5">
            <legend class="px-1 text-sm font-semibold text-slate-900">Fournisseur</legend>
            <div class="grid gap-4 sm:grid-cols-2">
                @if ($shops->isNotEmpty())
                    <div class="sm:col-span-2">
                        <label for="f-shop" class="field-label">Boutique qui reçoit</label>
                        <select id="f-shop" name="shop_id" class="field-input" x-model="header.shop_id" required>
                            <option value="">Choisir…</option>
                            @foreach ($shops as $shop)
                                <option value="{{ $shop->id }}">{{ $shop->displayName() }}</option>
                            @endforeach
                        </select>
                        @error('shop_id')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                @endif
                <div class="sm:col-span-2">
                    <label for="f-supplier" class="field-label">Fournisseur</label>
                    <div class="flex gap-2">
                        <select id="f-supplier" name="supplier_id" class="field-input" x-model="header.supplier_id" @change="proposeTerms()" required>
                            <option value="">Choisir…</option>
                            <template x-for="s in suppliers" :key="s.id">
                                <option :value="String(s.id)" x-text="s.label" :selected="String(s.id) === String(header.supplier_id)"></option>
                            </template>
                        </select>
                        <button type="button" class="btn-secondary shrink-0" @click="openQuick('supplier', null)" aria-label="Nouveau fournisseur"><x-icon name="plus" /><span class="hidden sm:inline">Nouveau</span></button>
                    </div>
                    @error('supplier_id')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="f-invoice" class="field-label">N° de facture <span class="font-normal text-slate-500">(facultatif)</span></label>
                    <input id="f-invoice" name="invoice_number" class="field-input" x-model="header.invoice_number" maxlength="60" autocomplete="off">
                    @error('invoice_number')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="f-date" class="field-label">Date de l'achat</label>
                    <input id="f-date" name="purchased_on" type="date" class="field-input" x-model="header.purchased_on" @change="proposeDueOn()" :max="today" required>
                    @error('purchased_on')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="f-due" class="field-label">À payer avant le</label>
                    <input id="f-due" name="due_on" type="date" class="field-input" x-model="header.due_on" @input="header.due_edited = true" :min="header.purchased_on">
                    @error('due_on')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="f-warranty" class="field-label">Garantie du fournisseur <span class="font-normal text-slate-500">(jours, 0 = sans)</span></label>
                    <input id="f-warranty" name="warranty_days" type="number" min="0" max="730" step="1" inputmode="numeric" class="field-input tabular" x-model="header.warranty_days">
                    @error('warranty_days')<p class="field-error">{{ $message }}</p>@enderror
                </div>
            </div>
        </fieldset>

        {{-- Téléphones et tablettes --}}
        <section class="mt-6">
            <h2 class="mb-3 flex items-baseline justify-between text-base font-semibold text-slate-900">
                <span>Téléphones et tablettes</span>
                <span class="text-sm font-normal text-slate-500" x-text="devices.length ? devices.length + (devices.length > 1 ? ' appareils' : ' appareil') : ''"></span>
            </h2>

            <template x-for="(line, i) in devices" :key="i">
                <fieldset class="mb-3 rounded-field border border-slate-200 bg-white p-4">
                    <legend class="sr-only" x-text="'Appareil ' + (i + 1)"></legend>
                    <div class="mb-3 flex items-center justify-between">
                        <p class="text-sm font-semibold text-slate-900" x-text="'Appareil ' + (i + 1)"></p>
                        <button type="button" class="text-sm font-medium text-red-700 hover:underline" @click="removeDevice(i)">Retirer</button>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="sm:col-span-2">
                            <label :for="'model-' + i" class="field-label">Modèle</label>
                            <div class="flex gap-2">
                                <select :id="'model-' + i" :name="`devices[${i}][phone_model_id]`" class="field-input" x-model="line.phone_model_id" @change="suggest(line)" required>
                                    <option value="">Choisir…</option>
                                    <template x-for="m in models" :key="m.id">
                                        <option :value="String(m.id)" x-text="m.label" :selected="String(m.id) === String(line.phone_model_id)"></option>
                                    </template>
                                </select>
                                <button type="button" class="btn-secondary shrink-0" @click="openQuick('model', i)" aria-label="Nouveau modèle"><x-icon name="plus" /><span class="hidden sm:inline">Nouveau</span></button>
                            </div>
                            <p class="field-error" x-show="err(`devices.${i}.phone_model_id`)" x-text="err(`devices.${i}.phone_model_id`)"></p>
                        </div>
                        <div class="sm:col-span-2">
                            <label :for="'imei-' + i" class="field-label">IMEI</label>
                            <input :id="'imei-' + i" :name="`devices[${i}][imei]`" class="field-input tabular" x-model="line.imei" inputmode="numeric" maxlength="20" autocomplete="off" required
                                   :aria-invalid="err(`devices.${i}.imei`) ? 'true' : null">
                            <p class="field-error" x-show="err(`devices.${i}.imei`)" x-text="err(`devices.${i}.imei`)"></p>
                            <p class="field-error" x-show="duplicateImei(i)">Cet IMEI est déjà saisi plus haut.</p>
                            <p class="mt-1.5 text-sm text-amber-800" x-show="!err(`devices.${i}.imei`) && imeiHint(line)" x-text="imeiHint(line)"></p>
                            <p class="mt-1.5 text-sm text-slate-500" x-show="!line.imei">15 chiffres, sous la batterie ou avec *#06#.</p>
                        </div>
                        <div class="sm:col-span-2">
                            <span class="field-label">État</span>
                            <div class="grid grid-cols-2 gap-2">
                                <label class="flex min-h-12 cursor-pointer items-center justify-center rounded-field border text-sm font-medium" :class="line.condition === 'neuf' ? 'border-primary bg-primary-light text-primary-dark' : 'border-slate-300 bg-white text-slate-700'">
                                    <input type="radio" class="sr-only" :name="`devices[${i}][condition]`" value="neuf" x-model="line.condition" @change="suggest(line)"> Neuf
                                </label>
                                <label class="flex min-h-12 cursor-pointer items-center justify-center rounded-field border text-sm font-medium" :class="line.condition === 'occasion' ? 'border-primary bg-primary-light text-primary-dark' : 'border-slate-300 bg-white text-slate-700'">
                                    <input type="radio" class="sr-only" :name="`devices[${i}][condition]`" value="occasion" x-model="line.condition" @change="suggest(line)"> Occasion
                                </label>
                            </div>
                        </div>
                        <div>
                            <label :for="'cost-' + i" class="field-label">Prix d'achat</label>
                            <div class="relative">
                                <input :id="'cost-' + i" :name="`devices[${i}][acquisition_cost]`" type="number" min="0" step="1" inputmode="numeric" class="field-input tabular pr-16" x-model="line.acquisition_cost" required>
                                <span class="pointer-events-none absolute inset-y-0 right-0 flex items-center pr-3 text-sm text-slate-500">FCFA</span>
                            </div>
                            <p class="field-error" x-show="err(`devices.${i}.acquisition_cost`)" x-text="err(`devices.${i}.acquisition_cost`)"></p>
                        </div>
                        <div>
                            <template x-if="canPrice(line)">
                                <div>
                                    <label :for="'price-' + i" class="field-label">Prix de vente <span class="font-normal text-slate-500">(facultatif)</span></label>
                                    <div class="relative">
                                        <input :id="'price-' + i" :name="`devices[${i}][sale_price]`" type="number" min="0" step="1" inputmode="numeric" class="field-input tabular pr-16" x-model="line.sale_price">
                                        <span class="pointer-events-none absolute inset-y-0 right-0 flex items-center pr-3 text-sm text-slate-500">FCFA</span>
                                    </div>
                                    <p class="mt-1.5 text-sm text-slate-500" x-show="line.suggested !== null" x-text="'Prix du dernier appareil identique : ' + formatFcfa(line.suggested)"></p>
                                    <p class="mt-1.5 text-sm text-amber-800" x-show="line.sale_price !== '' && line.acquisition_cost !== '' && Number(line.sale_price) < Number(line.acquisition_cost)">Prix de vente inférieur au prix d'achat.</p>
                                </div>
                            </template>
                            <template x-if="!canPrice(line)">
                                <p class="rounded-field bg-slate-50 px-3 py-2.5 text-sm text-slate-600" x-text="line.condition === 'neuf' ? 'Le patron enregistrera le prix de vente de cet appareil neuf.' : 'Le prix de vente sera fixé par le gérant ou le patron.'"></p>
                            </template>
                        </div>
                        <div>
                            <label :for="'storage-' + i" class="field-label">Capacité <span class="font-normal text-slate-500">(facultatif)</span></label>
                            <input :id="'storage-' + i" :name="`devices[${i}][storage]`" class="field-input" x-model="line.storage" maxlength="30" placeholder="128 Go" autocomplete="off">
                        </div>
                        <div>
                            <label :for="'color-' + i" class="field-label">Couleur <span class="font-normal text-slate-500">(facultatif)</span></label>
                            <input :id="'color-' + i" :name="`devices[${i}][color]`" class="field-input" x-model="line.color" maxlength="30" autocomplete="off">
                        </div>
                    </div>
                </fieldset>
            </template>

            <button type="button" class="btn-secondary w-full" @click="addDevice()"><x-icon name="plus" /> Ajouter un téléphone</button>
        </section>

        {{-- Accessoires --}}
        <section class="mt-6">
            <h2 class="mb-3 text-base font-semibold text-slate-900">Accessoires</h2>

            <template x-for="(line, i) in accessories" :key="i">
                <fieldset class="mb-3 rounded-field border border-slate-200 bg-white p-4">
                    <legend class="sr-only" x-text="'Accessoire ' + (i + 1)"></legend>
                    <div class="mb-3 flex items-center justify-between">
                        <p class="text-sm font-semibold text-slate-900" x-text="'Accessoire ' + (i + 1)"></p>
                        <button type="button" class="text-sm font-medium text-red-700 hover:underline" @click="removeAccessory(i)">Retirer</button>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-3">
                        <div class="sm:col-span-3">
                            <label :for="'acc-' + i" class="field-label">Article</label>
                            <div class="flex gap-2">
                                <select :id="'acc-' + i" :name="`accessories[${i}][accessory_id]`" class="field-input" x-model="line.accessory_id" required>
                                    <option value="">Choisir…</option>
                                    <template x-for="a in accessoryCatalog" :key="a.id">
                                        <option :value="String(a.id)" x-text="a.label" :selected="String(a.id) === String(line.accessory_id)"></option>
                                    </template>
                                </select>
                                <button type="button" class="btn-secondary shrink-0" @click="openQuick('accessory', i)" aria-label="Nouvel accessoire"><x-icon name="plus" /><span class="hidden sm:inline">Nouveau</span></button>
                            </div>
                            <p class="field-error" x-show="err(`accessories.${i}.accessory_id`)" x-text="err(`accessories.${i}.accessory_id`)"></p>
                        </div>
                        <div>
                            <label :for="'qty-' + i" class="field-label">Quantité</label>
                            <input :id="'qty-' + i" :name="`accessories[${i}][quantity]`" type="number" min="1" step="1" inputmode="numeric" class="field-input tabular" x-model="line.quantity" required>
                            <p class="field-error" x-show="err(`accessories.${i}.quantity`)" x-text="err(`accessories.${i}.quantity`)"></p>
                        </div>
                        <div>
                            <label :for="'ucost-' + i" class="field-label">Prix d'achat unitaire</label>
                            <div class="relative">
                                <input :id="'ucost-' + i" :name="`accessories[${i}][unit_cost]`" type="number" min="0" step="1" inputmode="numeric" class="field-input tabular pr-16" x-model="line.unit_cost" required>
                                <span class="pointer-events-none absolute inset-y-0 right-0 flex items-center pr-3 text-sm text-slate-500">FCFA</span>
                            </div>
                            <p class="field-error" x-show="err(`accessories.${i}.unit_cost`)" x-text="err(`accessories.${i}.unit_cost`)"></p>
                        </div>
                        <div x-show="canPriceUsed">
                            <label :for="'aprice-' + i" class="field-label">Prix de vente <span class="font-normal text-slate-500">(si nouveau)</span></label>
                            <div class="relative">
                                <input :id="'aprice-' + i" :name="`accessories[${i}][sale_price]`" type="number" min="0" step="1" inputmode="numeric" class="field-input tabular pr-16" x-model="line.sale_price">
                                <span class="pointer-events-none absolute inset-y-0 right-0 flex items-center pr-3 text-sm text-slate-500">FCFA</span>
                            </div>
                            <p class="mt-1.5 text-sm text-slate-500">Ignoré si l'article a déjà un prix dans la boutique.</p>
                        </div>
                    </div>
                </fieldset>
            </template>

            <button type="button" class="btn-secondary w-full" @click="addAccessory()"><x-icon name="plus" /> Ajouter un accessoire</button>
        </section>

        {{-- Règlement : total à comparer avec la facture papier, puis ce qui est payé maintenant. --}}
        <fieldset class="mt-6 rounded-field border border-slate-200 bg-white p-4 sm:p-5">
            <legend class="px-1 text-sm font-semibold text-slate-900">Règlement</legend>
            <dl class="space-y-1 text-sm">
                <div class="flex justify-between gap-3">
                    <dt class="text-slate-500">Total de la facture</dt>
                    <dd class="font-semibold text-slate-900 tabular" x-text="formatFcfa(total)"></dd>
                </div>
                @if ($showCredits)
                    <div class="flex justify-between gap-3" x-show="creditUsed > 0" x-cloak>
                        <dt class="text-slate-500">Avoir utilisé</dt>
                        <dd class="font-medium text-slate-900 tabular" x-text="'− ' + formatFcfa(creditUsed)"></dd>
                    </div>
                    <div class="flex justify-between gap-3" x-show="creditUsed > 0" x-cloak>
                        <dt class="text-slate-500">Reste à payer</dt>
                        <dd class="font-semibold text-slate-900 tabular" x-text="formatFcfa(toPay)"></dd>
                    </div>
                @endif
            </dl>

            @error('settlement.mode')<p class="field-error">{{ $message }}</p>@enderror

            @if ($canSettle)
                <div class="mt-3 grid gap-2 sm:grid-cols-3">
                    @foreach (['entier' => 'Payée en entier', 'partiel' => 'Payée en partie', 'credit' => 'À crédit'] as $mode => $label)
                        <label class="flex min-h-12 cursor-pointer items-center justify-center rounded-field border text-sm font-medium has-focus-visible:outline-2 has-focus-visible:outline-primary" :class="settlement.mode === '{{ $mode }}' ? 'border-primary bg-primary-light text-primary-dark' : 'border-slate-300 bg-white text-slate-700'">
                            <input type="radio" class="sr-only" name="settlement[mode]" value="{{ $mode }}" x-model="settlement.mode"> {{ $label }}
                        </label>
                    @endforeach
                </div>

                <div class="mt-4 grid gap-4 sm:grid-cols-2" x-show="settlement.mode !== 'credit'" x-cloak>
                    <div x-show="settlement.mode === 'partiel'" class="sm:col-span-2">
                        <label for="f-paid" class="field-label">Montant payé</label>
                        <div class="relative">
                            <input id="f-paid" name="settlement[amount]" type="number" min="1" step="1" inputmode="numeric" class="field-input tabular pr-16" x-model="settlement.amount" autocomplete="off" :disabled="settlement.mode !== 'partiel'">
                            <span class="pointer-events-none absolute inset-y-0 right-0 flex items-center pr-3 text-sm text-slate-500">FCFA</span>
                        </div>
                    </div>
                    @error('settlement.amount')<p class="field-error sm:col-span-2">{{ $message }}</p>@enderror
                    <div>
                        <label for="f-from" class="field-label">Payé avec</label>
                        <select id="f-from" class="field-input" x-model="settlement.from">
                            @foreach ($payFrom as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        <input type="hidden" name="settlement[source]" :value="outside ? settlement.from : 'caisse'">
                        <input type="hidden" name="settlement[place]" :value="outside ? '' : settlement.from">
                        @error('settlement.source')<p class="field-error">{{ $message }}</p>@enderror
                        @error('settlement.place')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                    <div x-show="settlement.from !== 'banque'">
                        <label for="f-bucket" class="field-label">Moyen</label>
                        <select id="f-bucket" name="settlement[bucket]" class="field-input" x-model="settlement.bucket">
                            @foreach (\App\Enums\CashBucket::cases() as $bucket)
                                <option value="{{ $bucket->value }}">{{ $bucket->label() }}</option>
                            @endforeach
                        </select>
                        @error('settlement.bucket')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                    <div x-show="settlement.from === 'banque' || settlement.bucket !== 'especes'">
                        <label for="f-reference" class="field-label" x-text="settlement.from === 'banque' ? 'Référence du virement ou numéro du chèque' : 'Référence de la transaction'">Référence de la transaction</label>
                        <input id="f-reference" name="settlement[reference]" class="field-input tabular" x-model="settlement.reference" maxlength="100" autocomplete="off">
                        @error('settlement.reference')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                    @if (auth()->user()->isPatron())
                        <div x-show="outside">
                            <label for="f-paid-on" class="field-label">Date du paiement <span class="font-normal text-slate-500">(vide = aujourd'hui)</span></label>
                            <input id="f-paid-on" name="settlement[paid_on]" type="date" class="field-input" x-model="settlement.paid_on" :max="today" :disabled="settlement.mode === 'credit' || ! outside">
                            @error('settlement.paid_on')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                    @endif
                </div>
            @else
                <p class="mt-3 text-sm text-slate-600">Enregistrée à crédit.</p>
            @endif
        </fieldset>

        <div class="sticky bottom-16 mt-6 flex gap-3 border-t border-slate-200 bg-slate-50 py-3 lg:static lg:border-0 lg:bg-transparent">
            <button type="submit" class="btn-primary flex-1 sm:flex-none" :disabled="sending">
                <span x-text="sending ? 'Enregistrement…' : 'Enregistrer la facture'">Enregistrer la facture</span>
            </button>
        </div>

        {{-- Création rapide d'un modèle, d'un accessoire ou d'un fournisseur --}}
        <div x-show="quick.open" x-cloak class="fixed inset-0 z-40 flex items-end justify-center bg-slate-900/40 sm:items-center" @keydown.escape.window="quick.open = false">
            <div class="w-full max-w-md rounded-t-xl bg-white p-5 sm:rounded-xl" role="dialog" aria-modal="true" aria-labelledby="quick-title" @click.outside="quick.open = false">
                <h2 id="quick-title" class="text-base font-semibold text-slate-900" x-text="{ model: 'Nouveau modèle', accessory: 'Nouvel accessoire', supplier: 'Nouveau fournisseur' }[quick.kind]"></h2>
                <p class="mt-1 text-sm text-slate-600" x-text="quick.kind === 'supplier' ? 'Fiche commune à toutes les boutiques.' : 'Ajouté au catalogue commun à toutes les boutiques.'"></p>
                <div class="mt-4 space-y-4">
                    <template x-if="quick.kind === 'model'">
                        <div class="space-y-4">
                            <div>
                                <label for="quick-brand" class="field-label">Marque</label>
                                <input id="quick-brand" class="field-input" x-model="quick.brand" maxlength="60" autocomplete="off">
                            </div>
                            <div>
                                <label for="quick-category" class="field-label">Catégorie</label>
                                <select id="quick-category" class="field-input" x-model="quick.category">
                                    @foreach (\App\Models\PhoneModel::CATEGORIES as $key => $label)
                                        <option value="{{ $key }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                    </template>
                    <div>
                        <label for="quick-name" class="field-label" x-text="quick.kind === 'model' ? 'Modèle' : 'Nom'"></label>
                        <input id="quick-name" class="field-input" x-model="quick.name" maxlength="120" autocomplete="off" @keydown.enter.prevent="saveQuick()">
                    </div>
                    <template x-if="quick.kind === 'supplier'">
                        <div class="grid grid-cols-2 gap-4">
                            <div>
                                <label for="quick-terms" class="field-label">Délai de paiement <span class="font-normal text-slate-500">(jours)</span></label>
                                <input id="quick-terms" type="number" min="0" max="365" step="1" inputmode="numeric" class="field-input tabular" x-model="quick.terms" placeholder="0">
                            </div>
                            <div>
                                <label for="quick-warranty" class="field-label">Garantie <span class="font-normal text-slate-500">(jours)</span></label>
                                <input id="quick-warranty" type="number" min="0" max="730" step="1" inputmode="numeric" class="field-input tabular" x-model="quick.warranty" placeholder="0">
                            </div>
                        </div>
                    </template>
                    <p class="field-error" x-show="quick.error" x-text="quick.error"></p>
                    <label x-show="quick.similar" class="flex min-h-12 cursor-pointer items-start gap-3 rounded-field border border-amber-200 bg-amber-50 px-4 py-3">
                        <input type="checkbox" class="mt-0.5 size-5 shrink-0 accent-primary" x-model="quick.confirm">
                        <span class="text-sm text-amber-900">Ce n'est pas un doublon : créer quand même.</span>
                    </label>
                </div>
                <div class="mt-5 flex gap-3">
                    <button type="button" class="btn-primary flex-1" @click="saveQuick()" :disabled="quick.busy">Ajouter</button>
                    <button type="button" class="btn-secondary" @click="quick.open = false">Annuler</button>
                </div>
            </div>
        </div>
    </form>
</x-layouts.app>
