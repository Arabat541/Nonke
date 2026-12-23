@php
    $deviceLabel = fn ($device) => trim($device->phoneModel->label().' '.$device->storage);
    $warrantyEnd = $afterSale->warrantyEndsAt();
    $isTrade = $afterSale->sale->isTradeIn();
    $paymentErrors = collect($errors->getBag('default')->toArray())->filter(fn ($v, $k) => str_starts_with($k, 'payments'))->all();
@endphp
<x-layouts.app :title="'SAV '.$afterSale->number">
    <x-page-header :title="'SAV '.$afterSale->number" :back="route('sav.index')" :subtitle="$afterSale->sale->customer?->name" />

    @foreach (['after_sale', 'amount', 'place'] as $key)
        @error($key)<div role="alert" class="mb-4 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>@enderror
    @endforeach

    <dl class="mb-6 grid grid-cols-2 gap-3 rounded-field border border-slate-200 bg-white p-4 text-sm sm:grid-cols-3">
        <div><dt class="text-slate-500">Statut</dt><dd class="mt-0.5"><x-after-sales.status :after-sale="$afterSale" /></dd></div>
        <div><dt class="text-slate-500">Vente</dt><dd class="font-medium text-slate-900"><a href="{{ route('ventes.show', $afterSale->sale) }}" class="text-primary hover:underline">{{ $afterSale->sale->displayNumber() }}</a></dd></div>
        <div><dt class="text-slate-500">Garantie</dt><dd class="font-medium text-slate-900">{{ $warrantyEnd ? 'jusqu\'au '.$warrantyEnd->format('d/m/Y') : 'Aucune' }}</dd></div>
        <div class="col-span-2 sm:col-span-3">
            <dt class="text-slate-500">Appareil rendu</dt>
            <dd class="font-medium text-slate-900">
                @if (in_array($afterSale->device_id, $visibleDevices, true))<a href="{{ route('appareils.show', $afterSale->device) }}" class="hover:underline">{{ $deviceLabel($afterSale->device) }}</a>@else{{ $deviceLabel($afterSale->device) }}@endif
                <span class="tabular font-normal text-slate-600">· IMEI {{ $afterSale->device->imei }}</span>
            </dd>
        </div>
        <div class="col-span-2 sm:col-span-3"><dt class="text-slate-500">Motif du retour</dt><dd class="text-slate-900">{{ $afterSale->reason }}</dd></div>
        <div><dt class="text-slate-500">Ouvert par</dt><dd class="font-medium text-slate-900">{{ $afterSale->opener?->name }} <span class="font-normal text-slate-500 tabular">· {{ $afterSale->opened_at->format('d/m/Y H:i') }}</span></dd></div>
        @if ($afterSale->decision)
            <div><dt class="text-slate-500">Décision</dt><dd class="font-medium text-slate-900">{{ $afterSale->decisionLabel() }} <span class="font-normal text-slate-500">· {{ $afterSale->decider?->name }}, {{ $afterSale->decided_at?->format('d/m/Y H:i') }}</span></dd></div>
        @endif
        @if ($afterSale->decision_note)
            <div class="col-span-2 sm:col-span-3"><dt class="text-slate-500">Note</dt><dd class="text-slate-900">{{ $afterSale->decision_note }}</dd></div>
        @endif
        @if ($afterSale->repair_cost !== null)
            <div><dt class="text-slate-500">Coût de la réparation</dt><dd class="font-medium tabular text-slate-900">{{ fcfa($afterSale->repair_cost) }}</dd></div>
        @endif
        @if ($afterSale->replacement)
            <div class="col-span-2 sm:col-span-3">
                <dt class="text-slate-500">Appareil remis</dt>
                <dd class="font-medium text-slate-900">
                    @if (in_array($afterSale->replacement_device_id, $visibleDevices, true))<a href="{{ route('appareils.show', $afterSale->replacement) }}" class="hover:underline">{{ $deviceLabel($afterSale->replacement) }}</a>@else{{ $deviceLabel($afterSale->replacement) }}@endif
                    <span class="tabular font-normal text-slate-600">· IMEI {{ $afterSale->replacement->imei }}</span>
                </dd>
            </div>
            <div><dt class="text-slate-500">Prix du remplaçant</dt><dd class="font-medium tabular text-slate-900">{{ fcfa($afterSale->replacement_price) }}</dd></div>
            @if ($showCosts)
                <div><dt class="text-slate-500">Prix de revient du remplaçant</dt><dd class="font-medium tabular text-slate-900">{{ fcfa($afterSale->replacement_cost) }}</dd></div>
            @endif
            <div><dt class="text-slate-500">Complément payé</dt><dd class="font-medium tabular text-slate-900">{{ fcfa($afterSale->complement) }}</dd></div>
        @endif
        @if ($afterSale->refund_amount !== null)
            <div><dt class="text-slate-500">Remboursé</dt><dd class="font-medium tabular text-slate-900">{{ fcfa($afterSale->refund_amount) }}</dd></div>
        @endif
        @if ($afterSale->previous)
            <div><dt class="text-slate-500">SAV d'origine</dt><dd class="font-medium"><a href="{{ route('sav.show', $afterSale->previous) }}" class="text-primary hover:underline">{{ $afterSale->previous->number }}</a></dd></div>
        @endif
        @foreach ($afterSale->next as $next)
            <div><dt class="text-slate-500">SAV du remplaçant</dt><dd class="font-medium"><a href="{{ route('sav.show', $next) }}" class="text-primary hover:underline">{{ $next->number }}</a></dd></div>
        @endforeach
    </dl>

    @if ($afterSale->payments->isNotEmpty())
        <h2 class="mb-3 text-base font-semibold text-slate-900">Paiements</h2>
        <ul class="mb-6 divide-y divide-slate-100 rounded-field border border-slate-200 bg-white text-sm">
            @foreach ($afterSale->payments as $payment)
                @php $isRefund = $payment->kind === \App\Enums\PaymentKind::Remboursement; @endphp
                <li class="flex items-center gap-3 px-4 py-3">
                    <div class="min-w-0 flex-1">
                        <p class="font-medium text-slate-900">{{ $isRefund ? 'Remboursement' : 'Complément' }} · {{ $payment->method->label() }}@if ($payment->network) · {{ $payment->network->label() }}@endif</p>
                        <p class="mt-0.5 text-xs text-slate-500 tabular">{{ $payment->created_at->format('d/m/Y H:i') }}@if ($payment->reference) · réf. {{ $payment->reference }}@endif · {{ $payment->user?->name }}</p>
                    </div>
                    <p class="tabular text-slate-900">{{ $isRefund ? '− ' : '' }}{{ fcfa($payment->amount) }}</p>
                </li>
            @endforeach
        </ul>
    @endif

    <div class="mb-6 space-y-4">
        @if ($afterSale->hasReceipt())
            <div class="flex flex-col gap-3 sm:flex-row">
                <a href="{{ route('sav.ticket', $afterSale) }}" target="_blank" class="btn-primary">Ticket</a>
                <a href="{{ route('sav.pdf', $afterSale) }}" target="_blank" class="btn-secondary">PDF A5</a>
            </div>
        @endif

        @if ($can['repair'])
            <section class="rounded-field border border-slate-200 bg-white p-4">
                <h2 class="mb-3 text-base font-semibold text-slate-900">Réparer</h2>
                <form method="POST" action="{{ route('sav.repair.start', $afterSale) }}" class="space-y-3" x-data="{ sending: false }" @submit="sending = true">
                    @csrf
                    <x-field name="note" label="Note" maxlength="500" autocomplete="off" placeholder="Ex. connecteur à changer" />
                    <button type="submit" class="btn-secondary w-full sm:w-auto" :disabled="sending">Lancer la réparation</button>
                </form>
            </section>
        @endif

        @if ($can['finish'])
            <section class="rounded-field border border-slate-200 bg-white p-4">
                <h2 class="mb-1 text-base font-semibold text-slate-900">Retour de réparation</h2>
                <p class="mb-3 text-sm text-slate-600">Le coût est payé avec l'argent de la boutique. 0 si la réparation n'a rien coûté.</p>
                <form method="POST" action="{{ route('sav.repair.finish', $afterSale) }}" class="space-y-4" x-data="{ sending: false }" @submit="sending = true">
                    @csrf
                    <x-number-field name="repair_cost" label="Coût de la réparation" unit="FCFA" />
                    <div>
                        <label for="f-place" class="field-label">Payé depuis</label>
                        <select id="f-place" name="place" class="field-input">
                            @foreach ($places as $place)
                                <option value="{{ $place->value }}" @selected(old('place', 'tiroir') === $place->value)>{{ $place->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                    @include('cash._entry')
                    <button type="submit" class="btn-primary w-full sm:w-auto" :disabled="sending">Terminer la réparation</button>
                </form>
            </section>
        @endif

        @if ($can['exchange'])
            <section class="rounded-field border border-slate-200 bg-white p-4">
                <h2 class="mb-1 text-base font-semibold text-slate-900">Échanger</h2>
                @if ($isTrade)
                    <p class="mb-3 text-sm text-slate-600">Le même téléphone (modèle, capacité, état) : rien à payer. Un autre : au moins {{ fcfa($afterSale->exchangeFloor()) }}, le client paie la différence.</p>
                @else
                    <p class="mb-3 text-sm text-slate-600">Le remplaçant doit coûter au moins {{ fcfa($afterSale->exchangeFloor()) }} ; le client paie la différence. Sinon, remboursez-le.</p>
                @endif
                <form method="GET" action="{{ route('sav.show', $afterSale) }}" class="flex flex-col gap-3 sm:flex-row sm:items-end">
                    <div class="flex-1">
                        <label for="f-remplacant" class="field-label">IMEI du remplaçant</label>
                        <input id="f-remplacant" name="remplacant" value="{{ $replacementImei }}" inputmode="numeric" maxlength="30" autocomplete="off" required
                               class="field-input tabular" @if ($quoteError || $errors->has('imei')) aria-invalid="true" aria-describedby="f-remplacant-error" @endif>
                        @if ($quoteError || $errors->has('imei'))<p id="f-remplacant-error" class="field-error">{{ $quoteError ?? $errors->first('imei') }}</p>@endif
                    </div>
                    <button class="btn-secondary">Vérifier</button>
                </form>

                @if ($quote)
                    @php [$replacement, $complement] = $quote; @endphp
                    <div class="mt-4 rounded-field bg-slate-50 px-4 py-3 text-sm">
                        <p class="font-medium text-slate-900">{{ $deviceLabel($replacement) }} <span class="tabular font-normal text-slate-600">· IMEI {{ $replacement->imei }}</span></p>
                        <p class="mt-0.5 tabular text-slate-700">Prix {{ fcfa($replacement->sale_price) }} · Complément {{ fcfa($complement) }}</p>
                    </div>
                    <script type="application/json" id="exchange-config">{!! json_encode(['total' => $complement, 'errors' => (object) $paymentErrors, 'payments' => array_values((array) old('payments', []))], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!}</script>
                    <form method="POST" action="{{ route('sav.exchange', $afterSale) }}" class="mt-4" novalidate
                          x-data="collectForm(JSON.parse(document.getElementById('exchange-config').textContent))" @submit="sending = true">
                        @csrf
                        <input type="hidden" name="imei" value="{{ $replacement->imei }}">
                        <input type="hidden" name="idempotency_key" value="{{ old('idempotency_key', $idempotencyKey) }}">
                        @if ($complement > 0)
                            <h3 class="mb-3 text-sm font-semibold text-slate-900">Encaisser le complément de {{ fcfa($complement) }}</h3>
                            @include('sales._payments')
                        @endif
                        <button type="submit" class="btn-primary mt-4 w-full sm:w-auto" :disabled="sending">Échanger</button>
                    </form>
                @endif
            </section>
        @endif

        @if ($can['refund'] && $isTrade && ! $returnable)
            <p class="rounded-field border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">L'ancien téléphone du client n'est plus en boutique : aucun argent n'est rendu. Réparez son téléphone ou donnez-lui-en un autre.</p>
        @elseif ($can['refund'])
            @php $refundable = $afterSale->refundableAmount(); @endphp
            <section class="rounded-field border border-slate-200 bg-white p-4">
                <h2 class="mb-1 text-base font-semibold text-slate-900">{{ $isTrade ? 'Rendre l\'ancien téléphone et '.fcfa($refundable) : 'Rembourser '.fcfa($refundable) }}</h2>
                @if ($afterSale->sale->isCredit())
                    <p class="mb-3 text-sm text-slate-600">Vente à crédit : on rend ce que le client a versé sur le prix, moins les accessoires qu'il garde. Les pénalités payées ne sont pas rendues et le crédit s'arrête.</p>
                @endif
                @if ($isTrade)
                    <p class="mb-3 text-sm text-slate-600">Si le client le souhaite : il reprend son ancien téléphone (IMEI {{ $returnable->imei }}) avec le complément payé. L'appareil du SAV revient en stock « à réparer ».</p>
                @else
                    <p class="mb-3 text-sm text-slate-600">Ce que le client a payé pour cet appareil. L'appareil revient en stock « à réparer ».</p>
                @endif
                <form method="POST" action="{{ route('sav.refund', $afterSale) }}" class="space-y-4" x-data="{ sending: false }"
                      @submit="if (! confirm('{{ $isTrade ? 'Rendre au client son ancien téléphone et '.fcfa($refundable) : 'Rembourser '.fcfa($refundable).' au client' }} ?')) { $event.preventDefault(); return; } sending = true">
                    @csrf
                    @if ($refundable > 0)
                        <div>
                            <label for="f-refund-place" class="field-label">Pris dans</label>
                            <select id="f-refund-place" name="place" class="field-input" required>
                                @foreach ($places as $place)
                                    <option value="{{ $place->value }}" @selected(old('place', 'tiroir') === $place->value)>{{ $place->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                        @include('cash._entry')
                    @else
                        <input type="hidden" name="place" value="tiroir">
                        <input type="hidden" name="bucket" value="especes">
                    @endif
                    <button type="submit" class="btn-primary w-full sm:w-auto" :disabled="sending">{{ $isTrade ? 'Rendre l\'ancien téléphone' : 'Rembourser' }}</button>
                </form>
            </section>
        @endif

        @if ($can['refuse'])
            <section class="rounded-field border border-slate-200 bg-white p-4">
                <h2 class="mb-1 text-base font-semibold text-slate-900">Refuser le SAV</h2>
                <p class="mb-3 text-sm text-slate-600">Défaut non couvert par la garantie (casse, oxydation…). Rien ne bouge.</p>
                <form method="POST" action="{{ route('sav.refuse', $afterSale) }}" class="space-y-3" x-data="{ sending: false }" @submit="sending = true">
                    @csrf
                    <x-field name="decision_note" label="Motif du refus" maxlength="500" :required="true" autocomplete="off" />
                    <button type="submit" class="btn-danger w-full sm:w-auto" :disabled="sending">Refuser le SAV</button>
                </form>
            </section>
        @endif
    </div>

    @if ($history->isNotEmpty())
        <h2 class="mb-3 text-base font-semibold text-slate-900">Historique</h2>
        <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white text-sm">
            @foreach ($history as $entry)
                @php $rows = \App\Support\ActivityPresenter::changes('sav', $entry->properties->toArray()); @endphp
                <li class="px-4 py-3">
                    <p class="font-medium text-slate-900">{{ $entry->description }}</p>
                    <p class="mt-0.5 text-xs text-slate-500 tabular">{{ $entry->created_at->format('d/m/Y H:i') }}@if ($entry->causer) · {{ $entry->causer->name }}@endif</p>
                    @if ($rows)
                        <p class="mt-0.5 text-xs text-slate-600">{{ collect($rows)->map(fn ($r) => $r['label'].' : '.($r['old'] !== '' ? $r['old'].' → ' : '').$r['new'])->implode(' · ') }}</p>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</x-layouts.app>
