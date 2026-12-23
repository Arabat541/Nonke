{{-- Formulaire commun à « Payer » et « Avoir remboursé ». $action, $amountLabel, $placeLabel, $submit ; $choosesPurchase : facture et aperçu. --}}
<script type="application/json" id="money-config">{!! json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>

@if ($gone)<div role="alert" class="mb-4 rounded-field border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">{{ $gone }} Rien n'a été enregistré : choisissez à nouveau, puis saisissez le montant.</div>@endif

<form method="POST" action="{{ $action }}" class="space-y-4 rounded-field border border-slate-200 bg-white p-4"
      x-data="supplierMoneyForm(JSON.parse(document.getElementById('money-config').textContent))" @submit="sending = true">
    @csrf
    @include('cash._idempotency')

    @if ($choosesShop)
        <div>
            <label for="f-shop" class="field-label">Boutique</label>
            <select id="f-shop" name="shop_id" class="field-input" x-model="shop" @change="purchase = ''; propose()" required>
                <option value="">Choisir…</option>
                @foreach ($accounts as $account)
                    <option value="{{ $account['id'] }}" @selected($config['shop'] === $account['id'])>{{ $account['name'] }} · {{ fcfa($account['amount']) }}</option>
                @endforeach
            </select>
            @error('shop_id')<p class="field-error">{{ $message }}</p>@enderror
        </div>
    @endif

    @if ($choosesPurchase)
        <div>
            <label for="f-purchase" class="field-label">Facture à régler</label>
            <select id="f-purchase" name="purchase_id" class="field-input" x-model="purchase" @change="propose()">
                <option value="">La plus ancienne d'abord</option>
                <template x-for="p in account?.purchases ?? []" :key="p.id">
                    <option :value="String(p.id)" x-text="`${p.label} · ${formatFcfa(p.due)}`" :selected="String(p.id) === String(purchase)"></option>
                </template>
            </select>
            @error('purchase_id')<p class="field-error">{{ $message }}</p>@enderror
        </div>
    @endif

    <x-number-field name="amount" :label="$amountLabel" unit="FCFA" model="amount" autocomplete="off" />
    <p class="text-sm text-amber-800" x-show="account && Number(amount) > max && ! @js($errors->has('amount'))" x-cloak>Au plus <span class="tabular" x-text="formatFcfa(max)"></span>.</p>

    @if ($choosesPurchase)
        <div x-show="preview.length" x-cloak class="rounded-field bg-slate-50 px-3 py-2.5 text-sm">
            <p class="font-medium text-slate-900">Ce paiement règle</p>
            <ul class="mt-1 space-y-1">
                <template x-for="p in preview" :key="p.id">
                    <li class="flex justify-between gap-3">
                        <span class="min-w-0 text-slate-700"><span x-text="p.label"></span><span class="text-slate-500" x-text="p.left > 0 ? ` · reste ${formatFcfa(p.left)}` : ' · soldée'"></span></span>
                        <span class="shrink-0 tabular text-slate-900" x-text="formatFcfa(p.paid)"></span>
                    </li>
                </template>
            </ul>
        </div>
    @endif

    <div>
        <label for="f-place" class="field-label">{{ $placeLabel }}</label>
        <select id="f-place" name="place" class="field-input" x-model="place" required>
            @foreach ($places as $value => $label)
                <option value="{{ $value }}" @selected($config['place'] === $value)>{{ $label }}</option>
            @endforeach
        </select>
        @error('place')<p class="field-error">{{ $message }}</p>@enderror
    </div>
    @if (isset($places['hors_caisse']))
        <div x-show="['banque', 'hors_caisse'].includes(place)" x-cloak>
            <label for="f-paid_on" class="field-label">Date <span class="font-normal text-slate-500">(vide = aujourd'hui)</span></label>
            <input id="f-paid_on" name="paid_on" type="date" max="{{ today()->toDateString() }}" value="{{ old('paid_on') }}" class="field-input" :disabled="! ['banque', 'hors_caisse'].includes(place)">
            @error('paid_on')<p class="field-error">{{ $message }}</p>@enderror
        </div>
    @endif
    {{-- Champs masqués désactivés : ni envoyés, ni exigés par le navigateur. --}}
    <fieldset x-show="place !== 'banque'" :disabled="place === 'banque'">
        @include('cash._entry')
    </fieldset>
    @if (isset($places['banque']))
        <fieldset x-show="place === 'banque'" x-cloak :disabled="place !== 'banque'">
            <label for="f-bank-reference" class="field-label">Référence du virement ou numéro du chèque</label>
            <input id="f-bank-reference" name="reference" value="{{ old('reference') }}" maxlength="100" autocomplete="off" required class="field-input tabular"
                   @error('reference') aria-invalid="true" aria-describedby="f-bank-reference-error" @enderror>
            @error('reference')<p id="f-bank-reference-error" class="field-error">{{ $message }}</p>@enderror
        </fieldset>
    @endif
    <x-field name="note" label="Note" maxlength="255" autocomplete="off" />
    <button type="submit" class="btn-primary w-full sm:w-auto" :disabled="sending">{{ $submit }}</button>
</form>
