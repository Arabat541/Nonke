@php
    $user = auth()->user();
    $credit = $sale->creditPlan;
    // Un crédit pas encore signé se traite sur sa fiche.
    $canReview = ! $credit && \App\Actions\Sales\ReviewDiscount::allowed($user, $sale);
    $canChange = \App\Actions\Sales\ChangeDiscount::allowed($user, $sale) && $user->can('remises.accorder');
    $trade = $sale->tradeIn;
    $canChangeTrade = \App\Actions\TradeIns\ChangeTradeInPrice::allowed($user, $sale);
    $canCollect = \App\Actions\Sales\CollectSale::allowed($user, $sale);
    $canAbandon = ! $credit && \App\Actions\Sales\AbandonSale::allowed($user, $sale);
    $canCancel = \App\Actions\Sales\CancelSale::allowed($user, $sale);
    $cancelPlaces = array_values(array_filter(\App\Enums\CashPlace::cases(), fn ($place) => \App\Actions\Sales\CancelSale::allowed($user, $sale, $place)));
    // Troc payé dont l'ancien téléphone n'est plus en boutique : ni annulation ni argent rendu, un autre téléphone.
    $tradeGone = $trade && $trade->returned_at === null && $sale->status === \App\Enums\SaleStatus::Payee && ! $returnable;
    $paymentErrors = collect($errors->getBag('default')->toArray())->filter(fn ($v, $k) => str_starts_with($k, 'payments'))->all();
@endphp
<x-layouts.app :title="$sale->displayNumber()">
    @if (session('sale_saved_shop'))
        {{-- Vente enregistrée : le panier gardé dans le navigateur n'a plus lieu d'être. --}}
        <script>try { localStorage.removeItem('nonke.vente.{{ (int) session('sale_saved_shop') }}'); } catch (e) {}</script>
    @endif

    @if (session('trade_saved_shop'))
        <script>try { localStorage.removeItem('nonke.troc.{{ (int) session('trade_saved_shop') }}'); } catch (e) {}</script>
    @endif

    <x-page-header :title="$sale->displayNumber()" :back="route('ventes.index')" :subtitle="$sale->customer?->name" />

    @foreach (['sale', 'reason', 'discount', 'final_price', 'decision', 'note', 'amount', 'place'] as $key)
        @error($key)<div role="alert" class="mb-4 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>@enderror
    @endforeach

    @if ($credit)
        <a href="{{ route('credits.show', $credit) }}" class="mb-4 flex items-center gap-3 rounded-field border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-900 hover:bg-blue-100">
            <span class="min-w-0 flex-1"><span class="font-semibold">Vente à crédit · {{ $credit->displayNumber() }}</span><br>
                <span class="tabular">{{ $credit->isRunning() ? 'Reste à payer : '.fcfa($credit->owed()) : $credit->state->label() }}</span></span>
            <x-icon name="chevron-right" class="size-4" />
        </a>
    @endif

    <dl class="mb-6 grid grid-cols-2 gap-3 rounded-field border border-slate-200 bg-white p-4 text-sm sm:grid-cols-3">
        <div><dt class="text-slate-500">Statut</dt><dd class="mt-0.5"><x-sales.status :sale="$sale" /></dd></div>
        <div><dt class="text-slate-500">Vendeur</dt><dd class="font-medium text-slate-900">{{ $sale->seller?->name }}</dd></div>
        <div>
            <dt class="text-slate-500">Client</dt>
            <dd class="font-medium text-slate-900">
                @if ($sale->customer)<a href="{{ route('clients.show', $sale->customer) }}" class="tap underline decoration-slate-300">{{ $sale->customer->name }}</a>@else Sans client @endif
            </dd>
        </div>
        @if ($trade)
            <div><dt class="text-slate-500">Prix du téléphone</dt><dd class="font-medium tabular text-slate-900">{{ fcfa($sale->total) }}</dd></div>
            <div><dt class="text-slate-500">Prix de reprise</dt><dd class="font-medium tabular text-slate-900">− {{ fcfa($trade->final_price) }}</dd></div>
            <div><dt class="text-slate-500">Complément du client</dt><dd class="text-base font-semibold tabular text-slate-900">{{ fcfa($sale->amountDue()) }}</dd></div>
        @else
        <div><dt class="text-slate-500">Sous-total</dt><dd class="font-medium tabular text-slate-900">{{ fcfa($sale->subtotal) }}</dd></div>
        <div>
            <dt class="text-slate-500">Remise</dt>
            <dd class="font-medium tabular text-slate-900">
                {{ $sale->discount > 0 ? fcfa($sale->discount) : 'Aucune' }}
                @if ($sale->discount > 0 && $sale->discountAuthor)<span class="font-normal text-slate-500">· accordée par {{ $sale->discountAuthor->name }}</span>@endif
            </dd>
        </div>
        <div><dt class="text-slate-500">Total</dt><dd class="text-base font-semibold tabular text-slate-900">{{ fcfa($sale->total) }}</dd></div>
        @endif
        @if ($sale->warranty_days > 0)
            <div><dt class="text-slate-500">Garantie</dt><dd class="font-medium text-slate-900">{{ $sale->warranty_days }} jours @if ($sale->warrantyEndsAt()) · jusqu'au {{ $sale->warrantyEndsAt()->format('d/m/Y') }}@endif</dd></div>
        @endif
        @if ($sale->validator)
            <div><dt class="text-slate-500">{{ $trade ? 'Prix de reprise validé par' : 'Remise validée par' }}</dt><dd class="font-medium text-slate-900">{{ $sale->validator->name }}</dd></div>
        @endif
        @if ($sale->refusal_note)
            <div class="col-span-2 sm:col-span-3"><dt class="text-slate-500">Motif du refus</dt><dd class="text-slate-900">{{ $sale->refusal_note }}</dd></div>
        @endif
        @if ($sale->cancellation_reason)
            <div class="col-span-2 sm:col-span-3"><dt class="text-slate-500">Motif d'annulation</dt><dd class="text-slate-900">{{ $sale->cancellation_reason }}</dd></div>
        @endif
    </dl>

    <h2 class="mb-3 text-base font-semibold text-slate-900">{{ $trade ? 'Téléphone remis au client' : 'Articles' }}</h2>
    <ul class="mb-6 divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
        @foreach ($sale->items as $item)
            <li class="px-4 py-3">
                <div class="flex items-start gap-3">
                    <div class="min-w-0 flex-1">
                        <p class="text-sm font-medium text-slate-900">
                            @if ($item->isDevice() && in_array($item->item_id, $visibleDevices, true))<a href="{{ route('appareils.show', $item->item_id) }}" class="link">{{ $item->label }}</a>@else{{ $item->label }}@endif
                        </p>
                        <p class="mt-0.5 text-xs text-slate-500 tabular">
                            {{ $item->quantity }} × {{ fcfa($item->unit_price) }}@if ($item->discount_share > 0) · remise {{ fcfa($item->discount_share) }}@endif
                        </p>
                        @if ($item->returned_at)
                            <p class="mt-0.5 text-xs text-slate-500">{{ $item->afterSale?->decisionLabel() ?? 'Rendu' }} en SAV le {{ $item->returned_at->format('d/m/Y') }}</p>
                        @endif
                        @if ($canSeeCosts)
                            <p class="mt-0.5 text-xs text-slate-500 tabular">Prix de revient {{ fcfa($item->unit_cost * $item->quantity) }} · Bénéfice {{ fcfa($item->margin()) }}</p>
                        @endif
                    </div>
                    <p class="text-sm font-medium tabular text-slate-900">{{ fcfa($item->line_total) }}</p>
                </div>
                @if ($item->isDevice() && isset($openableDevices[$item->item_id]))
                    <a href="{{ route('sav.create', ['imei' => $openableDevices[$item->item_id]]) }}" class="btn-secondary mt-2 w-full sm:w-auto"><x-icon name="wrench" class="size-4" /> {{ $tradeGone ? 'Donner un autre téléphone (SAV)' : 'Ouvrir un SAV' }}</a>
                @endif
            </li>
        @endforeach
    </ul>

    @if ($trade)
        @include('sales._trade-in')
    @endif

    @if ($afterSales->isNotEmpty())
        <h2 class="mb-3 text-base font-semibold text-slate-900">SAV</h2>
        <ul class="mb-6 divide-y divide-slate-100 rounded-field border border-slate-200 bg-white text-sm">
            @foreach ($afterSales as $afterSale)
                <li>
                    <a href="{{ route('sav.show', $afterSale) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
                        <div class="min-w-0 flex-1">
                            <p class="font-medium text-slate-900">{{ $afterSale->number }}</p>
                            <p class="mt-0.5 text-xs text-slate-500 tabular">IMEI {{ $afterSale->device->imei }} · {{ $afterSale->opened_at->format('d/m/Y') }}</p>
                        </div>
                        <x-after-sales.status :after-sale="$afterSale" />
                        <x-icon name="chevron-right" class="size-4 text-slate-400" />
                    </a>
                </li>
            @endforeach
        </ul>
    @endif

    @if ($sale->payments->isNotEmpty())
        <h2 class="mb-3 text-base font-semibold text-slate-900">Paiements</h2>
        <ul class="mb-6 divide-y divide-slate-100 rounded-field border border-slate-200 bg-white text-sm">
            @foreach ($sale->payments as $payment)
                <li class="flex items-center gap-3 px-4 py-3">
                    <div class="min-w-0 flex-1">
                        <p class="font-medium text-slate-900">
                            {{ $payment->kind === \App\Enums\PaymentKind::Remboursement ? 'Remboursement' : ($credit ? ($payment->credit_payment_id ? 'Échéance' : 'Acompte') : 'Encaissement') }} · {{ $payment->method->label() }}@if ($payment->network) · {{ $payment->network->label() }}@endif
                        </p>
                        <p class="mt-0.5 text-xs text-slate-500 tabular">{{ $payment->created_at->format('d/m/Y H:i') }}@if ($payment->reference) · réf. {{ $payment->reference }}@endif · {{ $payment->user?->name }}</p>
                    </div>
                    <p class="tabular text-slate-900">{{ $payment->kind === \App\Enums\PaymentKind::Remboursement ? '− ' : '' }}{{ fcfa($payment->amount) }}</p>
                </li>
            @endforeach
        </ul>
    @endif

    {{-- Actions selon le statut et les droits --}}
    <div class="mb-6 space-y-4">
        @if ($sale->number && in_array($sale->status, [\App\Enums\SaleStatus::Payee, \App\Enums\SaleStatus::Annulee], true))
            <div class="flex flex-col gap-3 sm:flex-row">
                <a href="{{ route('ventes.ticket', $sale) }}" target="_blank" class="btn-primary">Ticket</a>
                <a href="{{ route('ventes.pdf', $sale) }}" target="_blank" class="btn-secondary">PDF A5</a>
            </div>
        @endif

        @if ($canReview)
            <section class="rounded-field border border-slate-200 bg-white p-4">
                <h2 class="mb-1 text-base font-semibold text-slate-900">{{ $trade ? 'Prix de reprise à valider' : 'Remise à valider' }}</h2>
                @if ($trade)
                    <p class="mb-3 text-sm text-slate-600">Reprise à {{ fcfa($trade->final_price) }} pour un prix suggéré de {{ fcfa($trade->suggested_price) }} (sans validation jusqu'à {{ fcfa(\App\Models\TradeIn::capFor($trade->suggested_price)) }}).</p>
                @else
                    <p class="mb-3 text-sm text-slate-600">Remise de {{ fcfa($sale->discount) }} (plafond sans validation : {{ fcfa($sale->discountCap()) }}).</p>
                @endif
                <form method="POST" action="{{ route('ventes.review', $sale) }}" class="space-y-3">
                    @csrf
                    <div>
                        <label for="f-note" class="field-label">Note <span class="font-normal text-slate-500">(facultatif, pour un refus)</span></label>
                        <input id="f-note" name="note" class="field-input" maxlength="500" autocomplete="off">
                    </div>
                    <div class="flex flex-col gap-3 sm:flex-row">
                        <button name="decision" value="accepter" class="btn-primary">{{ $trade ? 'Accepter le prix' : 'Accepter la remise' }}</button>
                        <button name="decision" value="refuser" class="btn-danger">{{ $trade ? 'Refuser le prix' : 'Refuser la remise' }}</button>
                    </div>
                </form>
            </section>
        @endif

        @if ($canCollect)
            <section class="rounded-field border border-slate-200 bg-white p-4">
                <h2 class="mb-3 text-base font-semibold text-slate-900">Encaisser {{ fcfa($sale->amountDue()) }}</h2>
                @if ($trade)<p class="mb-3 text-sm text-slate-600">Le client remet son ancien téléphone maintenant : il entre en stock « à réparer ».</p>@endif
                <script type="application/json" id="collect-config">{!! json_encode(['total' => $sale->amountDue(), 'errors' => (object) $paymentErrors, 'payments' => array_values((array) old('payments', []))], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>
                <form method="POST" action="{{ route('ventes.collect', $sale) }}" novalidate x-data="collectForm(JSON.parse(document.getElementById('collect-config').textContent))" @submit="sending = true">
                    @csrf
                    @if ($sale->amountDue() > 0)
                        @include('sales._payments')
                    @endif
                    <button type="submit" class="btn-primary mt-4 w-full sm:w-auto" :disabled="sending">Encaisser</button>
                </form>
            </section>
        @endif

        @if ($canChange)
            <section class="rounded-field border border-slate-200 bg-white p-4">
                <h2 class="mb-3 text-base font-semibold text-slate-900">Changer la remise</h2>
                <form method="POST" action="{{ route('ventes.discount', $sale) }}" class="flex flex-col gap-3 sm:flex-row sm:items-end">
                    @csrf @method('PATCH')
                    <div class="flex-1">
                        <label for="f-new-discount" class="field-label">Nouvelle remise (FCFA)</label>
                        <input id="f-new-discount" name="discount" type="number" min="0" step="1" inputmode="numeric" class="field-input tabular" value="{{ old('discount', $sale->discount) }}" required>
                    </div>
                    <button class="btn-secondary">Changer la remise</button>
                </form>
            </section>
        @endif

        @if ($canChangeTrade)
            <section class="rounded-field border border-slate-200 bg-white p-4">
                <h2 class="mb-3 text-base font-semibold text-slate-900">Changer le prix de reprise</h2>
                <form method="POST" action="{{ route('ventes.trade-price', $sale) }}" class="flex flex-col gap-3 sm:flex-row sm:items-end">
                    @csrf @method('PATCH')
                    <div class="flex-1">
                        <label for="f-final-price" class="field-label">Nouveau prix de reprise (FCFA)</label>
                        <input id="f-final-price" name="final_price" type="number" min="0" max="{{ $sale->total }}" step="1" inputmode="numeric" class="field-input tabular" value="{{ old('final_price', $trade->final_price) }}" required>
                        <p class="mt-1.5 text-sm text-slate-500 tabular">Sans validation jusqu'à {{ fcfa(min($sale->total, \App\Models\TradeIn::capFor($trade->suggested_price))) }}.</p>
                    </div>
                    <button class="btn-secondary sm:mb-7">Changer le prix</button>
                </form>
            </section>
        @endif

        @if ($canAbandon)
            <form method="POST" action="{{ route('ventes.abandon', $sale) }}" onsubmit="return confirm('{{ $trade ? 'Abandonner ce troc ? Le téléphone réservé revient en stock.' : 'Abandonner cette vente ? Les articles reviennent en stock.' }}')">
                @csrf @method('PATCH')
                <button class="btn-danger w-full sm:w-auto">Abandonner</button>
            </form>
        @endif

        @if ($canCancel && $tradeGone)
            <section class="rounded-field border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                <h2 class="mb-1 text-base font-semibold">Annulation impossible</h2>
                <p>L'ancien téléphone du client n'est plus en boutique : aucun argent n'est rendu. Donnez-lui un autre téléphone par un SAV, même sans garantie.</p>
            </section>
        @elseif ($canCancel)
            <details class="rounded-field border border-slate-200 bg-white px-4 py-1.5" @if ($errors->hasAny(['reason', 'place'])) open @endif>
                <summary class="disclosure text-red-700">{{ $trade ? 'Annuler le troc' : ($credit ? 'Annuler le crédit' : 'Annuler la vente') }}</summary>
                <div class="pt-1 pb-3">
                @if ($credit)<p class="mb-3 text-sm text-slate-600">À rendre au client : {{ fcfa($sale->netPaid()) }}, pénalités comprises. Les échéances restantes ne seront plus dues.</p>@endif
                @if ($returnable)
                    <p class="mb-3 text-sm text-slate-600">À rendre au client : son ancien téléphone (IMEI {{ $returnable->imei }}) et {{ fcfa($sale->netPaid()) }}.</p>
                @endif
                <form method="POST" action="{{ route('ventes.cancel', $sale) }}" class="flex flex-col gap-3 sm:flex-row sm:items-end" onsubmit="return confirm('{{ $trade ? 'Annuler ce troc ? Le client reprend son ancien téléphone et son complément.' : 'Annuler cette vente ? Les articles reviennent en stock et le client est remboursé.' }}')">
                    @csrf @method('PATCH')
                    <div class="flex-1">
                        <label for="f-reason" class="field-label">Motif</label>
                        <input id="f-reason" name="reason" class="field-input" maxlength="255" autocomplete="off" required>
                    </div>
                    @if (count($cancelPlaces) > 1)
                        <div>
                            <label for="f-cancel-place" class="field-label">Remboursé depuis</label>
                            <select id="f-cancel-place" name="place" class="field-input">
                                @foreach ($cancelPlaces as $place)
                                    <option value="{{ $place->value }}" @selected(old('place', 'tiroir') === $place->value)>{{ $place->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                    <button class="btn-danger">{{ $trade ? 'Annuler le troc' : ($credit ? 'Annuler le crédit' : 'Annuler la vente') }}</button>
                </form>
            </div>
            </details>
        @endif
    </div>

    @if ($history->isNotEmpty())
        <h2 class="mb-3 text-base font-semibold text-slate-900">Historique</h2>
        <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white text-sm">
            @foreach ($history as $entry)
                <li class="px-4 py-3">
                    <p class="font-medium text-slate-900">{{ $entry->description }}</p>
                    <p class="mt-0.5 text-xs text-slate-500 tabular">
                        {{ $entry->created_at->format('d/m/Y H:i') }}@if ($entry->causer) · {{ $entry->causer->name }}@endif
                        @if ($entry->properties->get('note')) · {{ $entry->properties->get('note') }}@endif
                        @if ($entry->properties->get('reason')) · {{ $entry->properties->get('reason') }}@endif
                    </p>
                    @if ($entry->properties->has('trade_in_price'))
                        <p class="mt-0.5 text-xs text-slate-600 tabular">{{ collect(\App\Support\ActivityPresenter::changes('vente', $entry->properties->only(['trade_in_price', 'trade_in_before', 'suggested_price'])->toArray()))->map(fn ($r) => $r['label'].' : '.($r['old'] !== '' ? $r['old'].' → ' : '').$r['new'])->implode(' · ') }}</p>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</x-layouts.app>
