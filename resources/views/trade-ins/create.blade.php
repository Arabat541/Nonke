<x-layouts.app title="Nouveau troc">
    <x-page-header title="Nouveau troc" :back="route('ventes.index')" />
    @include('sales._tabs', ['active' => 'troc'])

    @if ($needsShop)
        <div class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center">
            <p class="text-sm font-medium text-slate-900">Choisissez la boutique où se fait le troc.</p>
            <p class="mt-1 text-sm text-slate-600">Utilisez le sélecteur en haut de l'écran : un troc se fait toujours dans une seule boutique.</p>
        </div>
    @else
        @if ($inventoryOpen)
            <div role="status" class="mb-4 rounded-field border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-900">
                Un inventaire est en cours : le troc sera pris en compte à la validation.
            </div>
        @endif

        <script type="application/json" id="trade-config">{!! json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>

        <form method="POST" action="{{ route('trocs.store') }}" novalidate
              x-data="tradeInForm(JSON.parse(document.getElementById('trade-config').textContent))" @submit="submit($event)">
            @csrf
            <input type="hidden" name="idempotency_key" :value="idempotencyKey">
            <input type="hidden" name="imei" :value="phone?.imei ?? ''">
            <input type="hidden" name="trade[suggested_price]" :value="suggested">

            <div x-show="restored" x-cloak class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-field border border-slate-200 bg-white px-4 py-3 text-sm text-slate-700">
                <span>Troc repris là où vous l'aviez laissé.</span>
                <button type="button" class="font-semibold text-primary hover:underline" @click="clearDraft()">Tout effacer</button>
            </div>
            @foreach (['shop', 'sale', 'trade', 'idempotency_key'] as $key)
                @error($key)<div role="alert" class="mb-4 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>@enderror
            @endforeach

            <ol class="mb-4 grid grid-cols-4 gap-1" aria-label="Étapes">
                @foreach (['Téléphone', 'Reprise', 'Prix', 'Paiement'] as $i => $label)
                    <li>
                        <button type="button" @click="go({{ $i + 1 }})" :aria-current="step === {{ $i + 1 }} ? 'step' : null"
                                class="w-full cursor-pointer border-t-4 px-1 pt-2 pb-1 text-left text-xs font-medium sm:text-sm"
                                :class="step === {{ $i + 1 }} ? 'border-primary text-primary-dark' : (step > {{ $i + 1 }} ? 'border-primary/40 text-slate-700' : 'border-slate-200 text-slate-500')">
                            <span class="tabular">{{ $i + 1 }}</span> {{ $label }}
                        </button>
                    </li>
                @endforeach
            </ol>

            {{-- 1. Téléphone voulu et client --}}
            <div x-show="step === 1" class="space-y-4">
                <section class="rounded-field border border-slate-200 bg-white p-4">
                    <h2 class="mb-2 text-base font-semibold text-slate-900">Téléphone voulu par le client</h2>
                    <template x-if="phone">
                        <div class="flex items-center justify-between gap-3">
                            <div class="min-w-0">
                                <p class="truncate text-sm font-medium text-slate-900" x-text="phone.label"></p>
                                <p class="text-xs text-slate-500 tabular" x-text="'IMEI ' + phone.imei"></p>
                                <p class="mt-1 text-base font-semibold tabular text-slate-900" x-text="formatFcfa(phone.price)"></p>
                            </div>
                            <button type="button" class="text-sm font-medium text-primary hover:underline" @click="phone = null">Changer</button>
                        </div>
                    </template>
                    <div x-show="!phone">
                        <label for="f-query" class="field-label">IMEI ou nom du modèle</label>
                        <input id="f-query" x-model="query" @input="onQuery()" @keydown.enter.prevent="search()" class="field-input" autocomplete="off" inputmode="search" placeholder="15 chiffres ou « Galaxy »…">
                        <p class="mt-1.5 text-sm text-slate-500" x-show="searchNote" x-text="searchNote"></p>
                        <ul class="mt-2 divide-y divide-slate-100 rounded-field border border-slate-200" x-show="results.length" x-cloak>
                            <template x-for="r in results" :key="r.id">
                                <li>
                                    <button type="button" class="flex w-full items-center gap-3 px-3 py-3 text-left hover:bg-slate-50" @click="pickPhone(r)">
                                        <span class="min-w-0 flex-1">
                                            <span class="block truncate text-sm font-medium text-slate-900" x-text="r.label"></span>
                                            <span class="block text-xs text-slate-500 tabular" x-text="'IMEI ' + r.imei"></span>
                                        </span>
                                        <span class="text-sm tabular text-slate-900" x-text="formatFcfa(r.sale_price)"></span>
                                    </button>
                                </li>
                            </template>
                        </ul>
                    </div>
                    <p class="field-error" x-show="err('imei')" x-text="err('imei')"></p>
                </section>
                @include('sales._customer')
            </div>

            {{-- 2. Ancien téléphone et état --}}
            <div x-show="step === 2" x-cloak class="space-y-4">
                <section class="grid gap-4 rounded-field border border-slate-200 bg-white p-4 sm:grid-cols-2">
                    <h2 class="text-base font-semibold text-slate-900 sm:col-span-2">Ancien téléphone du client</h2>
                    <div class="sm:col-span-2">
                        <label for="f-model" class="field-label">Modèle</label>
                        <div class="flex gap-2">
                            <select id="f-model" name="trade[phone_model_id]" class="field-input" x-model="trade.phone_model_id">
                                <option value="">Choisir…</option>
                                <template x-for="m in models" :key="m.id">
                                    <option :value="String(m.id)" x-text="m.label" :selected="String(m.id) === String(trade.phone_model_id)"></option>
                                </template>
                            </select>
                            <button type="button" class="btn-secondary shrink-0" x-show="!quick.open" @click="quick.open = true; $nextTick(() => document.getElementById('quick-brand').focus())" aria-label="Nouveau modèle"><x-icon name="plus" /><span class="hidden sm:inline">Nouveau</span></button>
                        </div>
                        <p class="field-error" x-show="err('trade.phone_model_id')" x-text="err('trade.phone_model_id')"></p>
                        <div class="mt-3 grid gap-3 rounded-field bg-slate-50 p-3 sm:grid-cols-2" x-show="quick.open" x-cloak @keydown.enter.prevent="saveQuick()">
                            <p class="text-sm text-slate-600 sm:col-span-2">Modèle absent de la liste : il sera ajouté au catalogue commun à toutes les boutiques.</p>
                            <div>
                                <label for="quick-brand" class="field-label">Marque</label>
                                <input id="quick-brand" class="field-input" x-model="quick.brand" maxlength="60" autocomplete="off">
                            </div>
                            <div>
                                <label for="quick-name" class="field-label">Modèle</label>
                                <input id="quick-name" class="field-input" x-model="quick.name" maxlength="100" autocomplete="off">
                            </div>
                            <div>
                                <label for="quick-category" class="field-label">Catégorie</label>
                                <select id="quick-category" class="field-input" x-model="quick.category">
                                    <option value="telephone">Téléphone</option>
                                    <option value="tablette">Tablette</option>
                                </select>
                            </div>
                            <p class="field-error sm:col-span-2" x-show="quick.error" x-text="quick.error"></p>
                            <label x-show="quick.similar" class="flex min-h-12 cursor-pointer items-start gap-3 rounded-field border border-amber-200 bg-amber-50 px-4 py-3 sm:col-span-2">
                                <input type="checkbox" class="mt-0.5 size-5 shrink-0 accent-primary" x-model="quick.confirm">
                                <span class="text-sm text-amber-900">Ce n'est pas un doublon : créer quand même.</span>
                            </label>
                            <div class="flex gap-3 sm:col-span-2">
                                <button type="button" class="btn-primary" @click="saveQuick()" :disabled="quick.busy">Ajouter</button>
                                <button type="button" class="btn-secondary" @click="quick.open = false">Annuler</button>
                            </div>
                        </div>
                    </div>
                    <div class="sm:col-span-2">
                        <label for="f-trade-imei" class="field-label">IMEI</label>
                        <input id="f-trade-imei" name="trade[imei]" class="field-input tabular" x-model="trade.imei" inputmode="numeric" maxlength="20" autocomplete="off">
                        <p class="field-error" x-show="err('trade.imei')" x-text="err('trade.imei')"></p>
                        <p class="mt-1.5 text-sm text-amber-800" x-show="imeiHint" x-text="imeiHint"></p>
                        <p class="mt-1.5 text-sm text-slate-500 tabular" x-show="!imeiHint" x-text="imeiDigits.length ? imeiDigits.length + ' chiffres sur 15' : '15 chiffres, avec *#06#. Comparez-le à celui de la boîte.'"></p>
                    </div>
                    <div>
                        <label for="f-storage" class="field-label">Capacité <span class="font-normal text-slate-500">(facultatif)</span></label>
                        <input id="f-storage" name="trade[storage]" class="field-input" x-model="trade.storage" maxlength="30" placeholder="128 Go" autocomplete="off">
                    </div>
                    <div>
                        <label for="f-color" class="field-label">Couleur <span class="font-normal text-slate-500">(facultatif)</span></label>
                        <input id="f-color" name="trade[color]" class="field-input" x-model="trade.color" maxlength="30" autocomplete="off">
                    </div>
                </section>

                <section class="rounded-field border border-slate-200 bg-white p-4">
                    <h2 class="text-base font-semibold text-slate-900">Conditions obligatoires</h2>
                    <p class="mt-0.5 mb-3 text-sm text-slate-600">Un seul « non » et le troc est impossible.</p>
                    <div class="space-y-4">
                        @foreach (\App\Support\TradeInForm::BLOCKING as $point => [$question, $refusal])
                            <fieldset>
                                <legend class="mb-1.5 text-sm font-medium text-slate-900">{{ $question }}</legend>
                                <div class="grid grid-cols-2 gap-2">
                                    @foreach (['oui' => 'Oui', 'non' => 'Non'] as $value => $label)
                                        <label class="flex min-h-12 cursor-pointer items-center justify-center rounded-field border text-sm font-medium has-focus-visible:outline-2 has-focus-visible:outline-primary"
                                               :class="trade.answers.{{ $point }} === '{{ $value }}' ? '{{ $value === 'oui' ? 'border-primary bg-primary-light text-primary-dark' : 'border-red-300 bg-red-50 text-red-800' }}' : 'border-slate-300 bg-white text-slate-700'">
                                            <input type="radio" class="sr-only" name="trade[answers][{{ $point }}]" value="{{ $value }}" x-model="trade.answers.{{ $point }}"> {{ $label }}
                                        </label>
                                    @endforeach
                                </div>
                                <p class="field-error" x-show="trade.answers.{{ $point }} === 'non'" x-cloak>{{ $refusal }}</p>
                                <p class="field-error" x-show="err('trade.answers.{{ $point }}') && trade.answers.{{ $point }} !== 'non'" x-text="err('trade.answers.{{ $point }}')"></p>
                            </fieldset>
                        @endforeach
                    </div>
                </section>

                @foreach (\App\Support\TradeInForm::GROUPS as $group => $points)
                    <section class="rounded-field border border-slate-200 bg-white p-4">
                        <h2 class="mb-3 text-base font-semibold text-slate-900">{{ $group }}</h2>
                        <div class="space-y-4">
                            @foreach ($points as $point => $question)
                                <fieldset>
                                    <legend class="mb-1.5 text-sm font-medium text-slate-900">{{ $question }}</legend>
                                    <div class="grid grid-cols-3 gap-2">
                                        @foreach (\App\Support\TradeInForm::answers($point) as $value => $label)
                                            <label class="flex min-h-12 cursor-pointer items-center justify-center rounded-field border px-1 text-center text-sm leading-tight font-medium has-focus-visible:outline-2 has-focus-visible:outline-primary"
                                                   :class="trade.answers.{{ $point }} === '{{ $value }}' ? '{{ $value === 'correct' ? 'border-primary bg-primary-light text-primary-dark' : 'border-amber-300 bg-amber-50 text-amber-900' }}' : 'border-slate-300 bg-white text-slate-700'">
                                                <input type="radio" class="sr-only" name="trade[answers][{{ $point }}]" value="{{ $value }}" x-model="trade.answers.{{ $point }}"> {{ $label }}
                                            </label>
                                        @endforeach
                                    </div>
                                    <p class="field-error" x-show="err('trade.answers.{{ $point }}')" x-text="err('trade.answers.{{ $point }}')"></p>
                                </fieldset>
                            @endforeach
                        </div>
                    </section>
                @endforeach

                <section class="rounded-field border border-slate-200 bg-white p-4">
                    <label class="flex min-h-12 cursor-pointer items-start gap-3">
                        <input type="checkbox" name="trade[declared]" value="1" class="mt-0.5 size-5 shrink-0 accent-primary" x-model="trade.declared">
                        <span class="text-sm text-slate-900">Le client déclare que ce téléphone est à lui, qu'il n'est pas volé et qu'il n'est pas à crédit chez un tiers. <span class="text-slate-500">Imprimé sur le reçu.</span></span>
                    </label>
                    <p class="field-error" x-show="err('trade.declared')" x-text="err('trade.declared')"></p>
                </section>
            </div>

            {{-- 3. Prix --}}
            <div x-show="step === 3" x-cloak class="space-y-4">
                <section class="rounded-field border border-slate-200 bg-white p-4">
                    <div class="flex items-start justify-between gap-3 text-sm">
                        <span class="min-w-0 truncate font-medium text-slate-900" x-text="phone?.label"></span>
                        <span class="shrink-0 font-medium tabular text-slate-900" x-text="formatFcfa(price)"></span>
                    </div>
                    <div class="mt-4">
                        <label for="f-start" class="field-label">Valeur de départ de l'ancien téléphone (FCFA)</label>
                        <input id="f-start" name="trade[starting_value]" type="number" min="1" step="1" inputmode="numeric" class="field-input tabular" x-model="trade.starting_value">
                        <p class="mt-1.5 text-sm text-slate-500">Ce qu'il vaudrait sans aucun défaut.</p>
                        <p class="field-error" x-show="err('trade.starting_value')" x-text="err('trade.starting_value')"></p>
                    </div>
                    <dl class="mt-4 space-y-1.5 text-sm">
                        <template x-for="d in defects" :key="d.point">
                            <div class="flex justify-between gap-3"><dt class="text-slate-600" x-text="d.label"></dt><dd class="shrink-0 tabular text-slate-900" x-text="'− ' + formatFcfa(d.amount)"></dd></div>
                        </template>
                        <div class="flex justify-between gap-3 border-t border-slate-100 pt-2 text-base font-semibold"><dt class="text-slate-900">Prix suggéré</dt><dd class="shrink-0 tabular text-slate-900" x-text="formatFcfa(suggested)"></dd></div>
                    </dl>
                    <p class="mt-2 text-sm text-amber-800" x-show="noAmounts">Aucune déduction n'est encore réglée : le prix suggéré ne tient pas compte des défauts. Le patron les saisit dans les réglages.</p>
                    <p class="field-error" x-show="err('trade.suggested_price')" x-text="err('trade.suggested_price')"></p>
                </section>

                <section class="rounded-field border border-slate-200 bg-white p-4">
                    <label for="f-final" class="field-label">Prix de reprise final (FCFA)</label>
                    <input id="f-final" name="trade[final_price]" type="number" min="0" step="1" inputmode="numeric" class="field-input tabular" x-model="trade.final_price" @input="trade.edited = $event.target.value !== ''">
                    <p class="mt-1.5 text-sm text-slate-500 tabular" x-show="canExceed && !needsValidation && startingValue > 0" x-text="'Jusqu\'à ' + formatFcfa(limit) + ' sans validation.'"></p>
                    <p class="mt-1.5 text-sm font-medium text-amber-800" x-show="needsValidation && canExceed">Au-dessus du plafond : le gérant ou le patron devra valider.</p>
                    <p class="field-error" x-show="err('trade.final_price')" x-text="err('trade.final_price')"></p>
                    <div class="mt-4 flex items-baseline justify-between gap-3 border-t border-slate-100 pt-3">
                        <span class="text-base font-semibold text-slate-900">Le client paie</span>
                        <span class="text-xl font-semibold tabular" :class="difference < 0 ? 'text-red-700' : 'text-slate-900'" x-text="difference < 0 ? '− ' + formatFcfa(-difference) : formatFcfa(difference)"></span>
                    </div>
                    <p class="field-error" x-show="difference < 0">La boutique ne rend pas d'argent : baissez le prix de reprise ou proposez un téléphone plus cher.</p>
                </section>
            </div>

            {{-- 4. Garantie et paiement --}}
            <div x-show="step === 4" x-cloak class="space-y-4">
                <section class="rounded-field border border-slate-200 bg-white p-4">
                    <dl class="space-y-1.5 text-sm">
                        <div class="flex justify-between gap-3"><dt class="text-slate-600" x-text="phone?.label"></dt><dd class="shrink-0 tabular text-slate-900" x-text="formatFcfa(price)"></dd></div>
                        <div class="flex justify-between gap-3"><dt class="text-slate-600">Ancien téléphone repris</dt><dd class="shrink-0 tabular text-slate-900" x-text="'− ' + formatFcfa(finalPrice)"></dd></div>
                        <div class="flex justify-between gap-3 border-t border-slate-100 pt-2 text-base font-semibold"><dt class="text-slate-900">Le client paie</dt><dd class="shrink-0 tabular text-slate-900" x-text="formatFcfa(total)"></dd></div>
                    </dl>
                </section>
                <section class="rounded-field border border-slate-200 bg-white p-4">
                    <label for="f-warranty" class="field-label">Garantie du téléphone remis (jours)</label>
                    <input id="f-warranty" name="warranty_days" type="number" min="0" step="1" inputmode="numeric" class="field-input tabular" x-model="warranty">
                    <p class="field-error" x-show="err('warranty_days')" x-text="err('warranty_days')"></p>
                </section>
                <section class="rounded-field border border-slate-200 bg-white p-4" x-show="!needsValidation && total > 0">
                    <h2 class="mb-2 text-base font-semibold text-slate-900">Paiement</h2>
                    <p class="mb-3 text-sm text-slate-600">Tout se paie maintenant : un troc n'est jamais à crédit.</p>
                    <template x-if="!needsValidation && total > 0">
                        <div>@include('sales._payments')</div>
                    </template>
                </section>
                <p class="field-error" x-show="err('payments') && (needsValidation || total === 0)" x-text="err('payments')"></p>
                <p class="text-sm text-slate-600" x-show="needsValidation">Le téléphone voulu est mis de côté. Le client garde son ancien téléphone et ne paie rien avant la décision du gérant ou du patron.</p>
            </div>

            <div class="sticky bottom-16 mt-6 flex flex-wrap gap-3 border-t border-slate-200 bg-slate-50 py-3 lg:static lg:border-0 lg:bg-transparent">
                {{-- Dans la barre fixe : visible où que soit la page. --}}
                <p role="alert" class="w-full rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" x-show="stepError" x-cloak x-text="stepError"></p>
                <button type="button" class="btn-secondary" x-show="step > 1" x-cloak @click="go(step - 1)">Retour</button>
                <button type="submit" class="btn-primary flex-1 sm:flex-none" :disabled="sending">
                    <span x-text="sending ? 'Envoi…' : (step < 4 ? 'Continuer' : (needsValidation ? 'Envoyer pour validation' : (total > 0 ? 'Encaisser' : 'Enregistrer le troc')))">Continuer</span>
                </button>
            </div>
        </form>
    @endif
</x-layouts.app>
