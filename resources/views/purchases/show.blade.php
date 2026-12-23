<x-layouts.app :title="'Facture '.$purchase->displayNumber()">
    @if (session('purchase_saved'))
        {{-- Facture enregistrée : le brouillon gardé dans le navigateur n'a plus lieu d'être. --}}
        <script>try { localStorage.removeItem('nonke.arrivage.{{ auth()->id() }}'); } catch (e) {}</script>
    @endif

    <x-page-header :title="'Facture du '.$purchase->purchased_on->format('d/m/Y')" :back="$showSupplier ? route('arrivages.index') : route('stock.devices')"
                   :subtitle="$purchase->supplier.' · '.$purchase->displayNumber()" />

    <dl class="mb-6 grid grid-cols-2 gap-3 rounded-field border border-slate-200 bg-white p-4 text-sm sm:grid-cols-4">
        <div><dt class="text-slate-500">Boutique</dt><dd class="font-medium text-slate-900">{{ $purchase->shop->displayName() }}</dd></div>
        <div><dt class="text-slate-500">Saisi par</dt><dd class="font-medium text-slate-900">{{ $purchase->user->name }}</dd></div>
        <div><dt class="text-slate-500">Le</dt><dd class="font-medium text-slate-900 tabular">{{ $purchase->created_at->format('d/m/Y H:i') }}</dd></div>
        @if ($showMoney)
            <div><dt class="text-slate-500">Total facturé</dt><dd class="font-semibold text-slate-900 tabular">{{ fcfa($purchase->total) }}</dd></div>
        @endif
        @if ($showSupplier && $purchase->supplier_id)
            <div class="col-span-2 sm:col-span-4"><a href="{{ route('fournisseurs.show', $purchase->supplier_id) }}" class="font-semibold text-primary hover:underline">Voir le fournisseur</a></div>
        @endif
    </dl>

    @if ($showMoney)
        <section class="mb-6 rounded-field border border-slate-200 bg-white p-4">
            <h2 class="mb-3 text-base font-semibold text-slate-900">Paiement du fournisseur</h2>
            <dl class="mb-4 grid grid-cols-2 gap-3 text-sm sm:grid-cols-3">
                <div><dt class="text-slate-500">État</dt><dd class="mt-0.5"><x-purchases.state :state="$purchase->state()" /></dd></div>
                <div><dt class="text-slate-500">À payer avant le</dt><dd class="font-medium text-slate-900 tabular">{{ $purchase->due_on?->format('d/m/Y') ?? '—' }}</dd></div>
                @if ($account['corrections'] !== 0)
                    <div><dt class="text-slate-500">Corrections</dt><dd class="font-medium text-slate-900 tabular">{{ $account['corrections'] > 0 ? '+ ' : '− ' }}{{ fcfa(abs($account['corrections'])) }}</dd></div>
                @endif
                <div><dt class="text-slate-500">Payé</dt><dd class="font-medium text-slate-900 tabular">{{ fcfa($account['paid']) }}</dd></div>
                @if ($account['credit'] !== 0)
                    <div><dt class="text-slate-500">{{ $account['credit'] > 0 ? 'Avoir utilisé' : 'Passé en avoir' }}</dt><dd class="font-medium text-slate-900 tabular">{{ fcfa(abs($account['credit'])) }}</dd></div>
                @endif
                <div><dt class="text-slate-500">Reste</dt><dd class="font-semibold text-slate-900 tabular">{{ fcfa($account['remaining']) }}</dd></div>
            </dl>

            @if ($entries->isNotEmpty())
                {{-- Effet de chaque ligne sur le reste dû. --}}
                <ul class="mb-4 divide-y divide-slate-100 text-sm">
                    @foreach ($entries as $entry)
                        @php $payment = $entry->document instanceof \App\Models\SupplierPayment ? $entry->document : null; $label = $entry->type === \App\Enums\SupplierEntryType::ImputationAvoir && $entry->amount > 0 ? 'Passé en avoir' : $entry->type->label(); @endphp
                        <li class="flex items-start justify-between gap-3 py-2">
                            <div class="min-w-0">
                                <p class="text-slate-900">@if ($payment)<a href="{{ route('paiements-fournisseur.show', $payment) }}" class="font-medium text-primary hover:underline">{{ $label }}</a>@else{{ $label }}@endif</p>
                                <p class="break-words text-xs text-slate-500 tabular">{{ ($payment?->paid_on ?? $entry->created_at)?->format('d/m/Y') }}@if ($payment) · {{ $payment->meansLabel() }}@if ($payment->reference) · {{ $payment->reference }}@endif @endif @if ($entry->reason) · {{ $entry->reason }}@endif @if ($entry->user) · {{ $entry->user->name }}@endif</p>
                            </div>
                            <span class="shrink-0 tabular text-slate-900">{{ $entry->amount > 0 ? '+ ' : '− ' }}{{ fcfa(abs($entry->amount)) }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif

            {{-- Facture soldée par quelqu'un d'autre pendant la saisie : le refus reste visible sans le formulaire. --}}
            @if (! $canPay || $account['remaining'] <= 0)
                @error('amount')<div role="alert" class="rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>@enderror
            @endif

            @if ($canPay && $account['remaining'] > 0)
                <form method="POST" action="{{ route('arrivages.pay', $purchase) }}" class="grid gap-4 sm:grid-cols-2" x-data="{ sending: false }" @submit="sending = true">
                    @csrf
                    <input type="hidden" name="idempotency_key" value="{{ $paymentKey }}">
                    <div>
                        <label for="f-place" class="field-label">Payé avec</label>
                        <select id="f-place" name="place" class="field-input">
                            @foreach ($places as $place)
                                <option value="{{ $place->value }}" @selected(old('place') === $place->value)>{{ $place->label() }}</option>
                            @endforeach
                        </select>
                        @error('place')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="f-bucket" class="field-label">Moyen</label>
                        <select id="f-bucket" name="bucket" class="field-input">
                            @foreach ($buckets as $bucket)
                                <option value="{{ $bucket->value }}" @selected(old('bucket') === $bucket->value)>{{ $bucket->label() }}</option>
                            @endforeach
                        </select>
                        @error('bucket')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="f-amount" class="field-label">Montant</label>
                        <div class="relative">
                            <input id="f-amount" name="amount" type="number" inputmode="numeric" step="1" min="1" max="{{ $account['remaining'] }}" required
                                   value="{{ old('amount', $account['remaining']) }}" class="field-input tabular pr-16" autocomplete="off">
                            <span class="pointer-events-none absolute inset-y-0 right-0 flex items-center pr-3 text-sm text-slate-500">FCFA</span>
                        </div>
                        @error('amount')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="f-reference" class="field-label">Référence <span class="font-normal text-slate-500">(obligatoire en mobile money)</span></label>
                        <input id="f-reference" name="reference" type="text" maxlength="100" value="{{ old('reference') }}" class="field-input" autocomplete="off">
                        @error('reference')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="sm:col-span-2">
                        <button type="submit" class="btn-primary w-full sm:w-auto" :disabled="sending">Payer le fournisseur</button>
                    </div>
                </form>
                @if (auth()->user()->isPatron())
                    <a href="{{ route('fournisseurs.paiements.create', [$purchase->supplier_id, 'boutique' => $purchase->shop_id, 'facture' => $purchase->id, 'place' => 'banque']) }}" class="mt-3 mr-5 inline-flex min-h-10 items-center text-sm font-semibold text-primary hover:underline">Payer par la banque</a>
                    <a href="{{ route('fournisseurs.paiements.create', [$purchase->supplier_id, 'boutique' => $purchase->shop_id, 'facture' => $purchase->id, 'place' => 'hors_caisse']) }}" class="mt-3 mr-5 inline-flex min-h-10 items-center text-sm font-semibold text-primary hover:underline">Payer hors caisse</a>
                @endif
            @endif

            @if ($correction)
                @include('purchases._correction')
            @endif
        </section>
    @endif

    @if ($devices->isNotEmpty())
        <h2 class="mb-3 text-base font-semibold text-slate-900">Téléphones et tablettes <span class="font-normal text-slate-500">({{ $devices->count() }})</span></h2>
        <ul class="mb-6 divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
            @foreach ($devices as $movement)
                @php $device = $movement->item; @endphp
                <li>
                    <a href="{{ route('appareils.show', $device) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium text-slate-900">{{ $device->phoneModel->label() }} <span class="font-normal text-slate-500">· {{ $device->condition->label() }}</span></p>
                            <p class="mt-0.5 text-xs text-slate-500 tabular">IMEI {{ $device->imei }}@if ($showCosts) · achat {{ fcfa($movement->unit_cost) }}@endif</p>
                        </div>
                        <span class="text-sm tabular text-slate-900">{{ $device->sale_price !== null ? fcfa($device->sale_price) : 'Sans prix' }}</span>
                        <x-icon name="chevron-right" class="size-4 text-slate-400" />
                    </a>
                </li>
            @endforeach
        </ul>
    @endif

    @if ($products->isNotEmpty())
        <h2 class="mb-3 text-base font-semibold text-slate-900">Accessoires</h2>
        <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
            @foreach ($products as $movement)
                <li>
                    <a href="{{ route('accessoires-stock.show', $movement->item) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium text-slate-900">{{ $movement->item->accessory->name }}</p>
                            <p class="mt-0.5 text-xs text-slate-500 tabular">{{ $movement->quantity }} pièce{{ $movement->quantity > 1 ? 's' : '' }}@if ($showCosts) · {{ fcfa($movement->unit_cost) }} l'unité@endif</p>
                        </div>
                        <x-icon name="chevron-right" class="size-4 text-slate-400" />
                    </a>
                </li>
            @endforeach
        </ul>
    @endif

    @can('stock.acheter')
        <a href="{{ route('arrivages.create') }}" class="btn-secondary mt-6 w-full sm:w-auto"><x-icon name="plus" /> Nouvelle facture</a>
    @endcan
</x-layouts.app>
