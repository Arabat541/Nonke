@php
    use App\Actions\Credits\CancelCreditPayment;
    use App\Actions\Credits\ChangeCreditTerms;
    use App\Actions\Credits\RecordCredit;
    use App\Actions\Credits\RecordCreditPayment;
    use App\Actions\Credits\RecordFormalNotice;
    use App\Actions\Credits\ReviewLateCustomer;
    use App\Actions\Credits\SignCredit;
    use App\Actions\Credits\WithdrawCredit;
    use App\Actions\Sales\AbandonSale;
    use App\Actions\Sales\CancelSale;
    use App\Actions\Sales\ReviewDiscount;
    use App\Enums\CashPlace;
    use App\Enums\CreditState;
    use App\Enums\SaleStatus;
    use App\Support\CreditMessages;

    $user = auth()->user();
    $preparing = $plan->state === CreditState::EnPreparation;
    $canChange = ChangeCreditTerms::allowed($user, $plan);
    $canSign = SignCredit::allowed($user, $plan);
    $canPay = RecordCreditPayment::allowed($user, $plan);
    $canWithdraw = WithdrawCredit::allowed($user, $sale);
    $seesPapers = $user->can('credits.creer');
    $places = fn (callable $allowed) => array_values(array_filter(CashPlace::cases(), $allowed));
    $overdue = $plan->overdue();
    $next = $plan->nextInstallment();
    $bag = collect($errors->getBag('default')->toArray());
    $oldPayments = array_values((array) old('payments', []));
    $json = fn (array $config) => json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);
@endphp
<x-layouts.app :title="$plan->displayNumber()">
    @if (session('credit_saved_shop'))
        <script>try { localStorage.removeItem('nonke.credit.{{ (int) session('credit_saved_shop') }}'); } catch (e) {}</script>
    @endif

    <x-page-header :title="$plan->displayNumber()" :back="route('credits.index')" :subtitle="$plan->customer->name.($user->isPatron() ? ' · '.$plan->shop->displayName() : '')" />

    {{-- « amount » et « payments » s'affichent dans leur formulaire, sauf la réduction d'une pénalité et une sortie d'argent refusée. --}}
    @foreach ($bag->except($canPay && old('idempotency_key') ? ['amount'] : [])->reject(fn ($v, $k) => str_starts_with($k, 'payments')) as $messages)
        <div role="alert" class="mb-4 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $messages[0] }}</div>
    @endforeach

    <dl class="mb-6 grid grid-cols-2 gap-3 rounded-field border border-slate-200 bg-white p-4 text-sm sm:grid-cols-3">
        <div><dt class="text-slate-500">État</dt><dd class="mt-0.5"><x-credits.status :plan="$plan" /></dd></div>
        <div><dt class="text-slate-500">Prix total</dt><dd class="font-medium tabular text-slate-900">{{ fcfa($sale->total) }}</dd></div>
        @if ($plan->isRunning() || $plan->state === \App\Enums\CreditState::Solde)
            <div><dt class="text-slate-500">Versé sur le prix</dt><dd class="font-medium tabular text-slate-900">{{ fcfa($plan->principalPaid()) }}</dd></div>
        @elseif (! $plan->signed_at)
            <div><dt class="text-slate-500">Acompte à la signature</dt><dd class="font-medium tabular text-slate-900">{{ fcfa($plan->deposit) }}</dd></div>
        @endif
        @if ($plan->isRunning())
            <div><dt class="text-slate-500">Reste à payer</dt><dd class="text-base font-semibold tabular text-slate-900">{{ fcfa($plan->owed()) }}</dd>@if ($plan->penaltiesDue() > 0)<dd class="text-xs text-red-700 tabular">dont {{ fcfa($plan->penaltiesDue()) }} de pénalités</dd>@endif</div>
            @if ($plan->isLate())
                <div><dt class="text-slate-500">En retard</dt><dd class="font-semibold tabular text-red-700">{{ fcfa($plan->overdueAmount()) }}</dd><dd class="text-xs text-red-700 tabular">{{ $plan->daysLate() }} jour{{ $plan->daysLate() > 1 ? 's' : '' }}</dd></div>
            @elseif ($next)
                <div><dt class="text-slate-500">Prochaine échéance</dt><dd class="font-medium tabular text-slate-900">{{ fcfa($next->remaining()) }}</dd><dd class="text-xs text-slate-500 tabular">le {{ $next->due_on->format('d/m/Y') }}</dd></div>
            @endif
        @elseif ($preparing)
            <div><dt class="text-slate-500">Reste après l'acompte</dt><dd class="text-base font-semibold tabular text-slate-900">{{ fcfa($sale->total - $plan->deposit) }}</dd></div>
        @endif
        <div><dt class="text-slate-500">Vendeur</dt><dd class="font-medium text-slate-900">{{ $sale->seller->name }}</dd></div>
        <div class="col-span-2 sm:col-span-3">
            <dt class="text-slate-500">Articles</dt>
            <dd class="text-slate-900">
                @foreach ($sale->items as $item)<p>{{ $item->isDevice() ? '' : $item->quantity.' × ' }}{{ $item->label }}</p>@endforeach
                @if (! $sale->items->contains(fn ($i) => $i->isDevice() && $i->item_id === $plan->device_id))
                    <p class="mt-1 font-medium">Échangé contre {{ trim($plan->device->phoneModel->label().' '.$plan->device->storage) }} · IMEI {{ $plan->device->imei }}</p>
                @endif
            </dd>
        </div>
    </dl>

    <div class="mb-6 space-y-4">
        {{-- Avant la signature : la prochaine chose à faire. --}}
        @if ($preparing && $sale->status === SaleStatus::Refusee)
            <section class="rounded-field border border-red-200 bg-red-50 p-4 text-sm text-red-800">
                <h2 class="text-base font-semibold">Crédit refusé</h2>
                <p class="mt-1">{{ $sale->refusal_note ?: 'Aucun motif donné.' }}</p>
                <p class="mt-1">Modifiez-le pour le renvoyer, ou abandonnez-le.</p>
            </section>
        @endif

        @if ($plan->awaitsDiscount())
            <section class="rounded-field border border-amber-200 bg-amber-50 p-4">
                <h2 class="mb-1 text-base font-semibold text-amber-900">Remise à valider</h2>
                <p class="text-sm text-amber-900 tabular">Remise de {{ fcfa($sale->discount) }} (plafond sans validation : {{ fcfa($sale->discountCap()) }}).</p>
                @if (ReviewDiscount::allowed($user, $sale))
                    <form method="POST" action="{{ route('ventes.review', $sale) }}" class="mt-3 space-y-3">
                        @csrf
                        <label for="f-note" class="field-label">Note <span class="font-normal text-slate-500">(facultatif, pour un refus)</span></label>
                        <input id="f-note" name="note" class="field-input" maxlength="500" autocomplete="off">
                        <div class="flex flex-col gap-3 sm:flex-row">
                            <button name="decision" value="accepter" class="btn-primary">Accepter la remise</button>
                            <button name="decision" value="refuser" class="btn-danger">Refuser la remise</button>
                        </div>
                    </form>
                @else
                    <p class="mt-1 text-sm text-amber-900">Le gérant ou le patron doit la valider avant le contrat.</p>
                @endif
            </section>
        @endif

        @if ($plan->awaitsPatron())
            <section class="rounded-field border border-amber-200 bg-amber-50 p-4">
                <h2 class="mb-1 text-base font-semibold text-amber-900">Client en retard : accord du patron</h2>
                <p class="text-sm text-amber-900">Ce client a une échéance en retard{{ $late['elsewhere'] && ! $late['here'] ? ' dans une autre boutique' : '' }}. Le téléphone reste mis de côté.</p>
                @if (ReviewLateCustomer::allowed($user, $plan))
                    <form method="POST" action="{{ route('credits.review', $plan) }}" class="mt-3 space-y-3">
                        @csrf
                        <a href="{{ route('clients.show', $plan->customer) }}" class="inline-block text-sm font-semibold text-primary hover:underline">Voir les crédits de ce client</a>
                        <div>
                            <label for="f-late-note" class="field-label">Note <span class="font-normal text-slate-500">(facultatif)</span></label>
                            <input id="f-late-note" name="note" class="field-input" maxlength="500" autocomplete="off">
                        </div>
                        <div class="flex flex-col gap-3 sm:flex-row">
                            <button name="decision" value="accepter" class="btn-primary">Accorder le crédit</button>
                            <button name="decision" value="refuser" class="btn-danger">Refuser le crédit</button>
                        </div>
                    </form>
                @endif
            </section>
        @endif

        @if ($plan->awaitsSignature() && ! $plan->isContractOfToday())
            <section class="rounded-field border border-amber-200 bg-amber-50 p-4">
                <h2 class="mb-1 text-base font-semibold text-amber-900">Contrat à refaire</h2>
                <p class="mb-3 text-sm text-amber-900">Il date du {{ $plan->issued_on->format('d/m/Y') }} : ses échéances seraient fausses. Le contrat du jour garde le même numéro.</p>
                @if ($canChange)
                    <form method="POST" action="{{ route('credits.refresh', $plan) }}">@csrf<button class="btn-primary w-full sm:w-auto">Refaire le contrat du jour</button></form>
                @endif
            </section>
        @elseif ($canSign)
            <section class="rounded-field border border-slate-200 bg-white p-4">
                <h2 class="mb-1 text-base font-semibold text-slate-900">1. Faire signer le contrat</h2>
                <p class="mb-3 text-sm text-slate-600">Deux exemplaires dans le même fichier. Le client signe les deux et recopie l'annexe 3 à la main. Il garde le sien.</p>
                <a href="{{ route('credits.contract', $plan) }}" target="_blank" class="btn-primary w-full sm:w-auto">Imprimer le contrat</a>
            </section>
            <section class="rounded-field border border-slate-200 bg-white p-4">
                <h2 class="mb-3 text-base font-semibold text-slate-900">2. Encaisser {{ fcfa($plan->deposit) }} et remettre le téléphone</h2>
                <script type="application/json" id="sign-config">{!! $json(['total' => $plan->deposit, 'errors' => (object) $bag->all(), 'payments' => $oldPayments]) !!}</script>
                <form method="POST" action="{{ route('credits.sign', $plan) }}" enctype="multipart/form-data" novalidate class="space-y-4"
                      x-data="creditSignForm(JSON.parse(document.getElementById('sign-config').textContent))" @submit="sending = true">
                    @csrf
                    <div>
                        <label for="f-photos" class="field-label">Photos du contrat signé <span class="font-normal text-slate-500">({{ SignCredit::MAX_PHOTOS }} au plus)</span></label>
                        <input id="f-photos" name="photos[]" type="file" accept="image/*" multiple class="field-input py-2.5" @change="onPhotos($event)">
                        <p class="mt-1.5 text-sm text-slate-500">Au moins la page des signatures et l'annexe 3.</p>
                    </div>
                    @include('sales._payments')
                    <button type="submit" class="btn-primary w-full sm:w-auto" :disabled="sending || shrinking" x-text="shrinking ? 'Préparation des photos…' : (sending ? 'Envoi…' : 'Contrat signé, encaisser l\'acompte')">Contrat signé, encaisser l'acompte</button>
                </form>
            </section>
        @endif

        @if ($canChange || ($preparing && AbandonSale::allowed($user, $sale)))
            <div class="flex flex-col gap-3 sm:flex-row">
                @if ($canChange)<a href="{{ route('credits.edit', $plan) }}" class="btn-secondary">Modifier le crédit</a>@endif
                @if (AbandonSale::allowed($user, $sale))
                    <form method="POST" action="{{ route('ventes.abandon', $sale) }}" onsubmit="return confirm('Abandonner ce crédit ? Les articles reviennent en stock.')">
                        @csrf @method('PATCH')
                        <button class="btn-danger w-full sm:w-auto">Abandonner</button>
                    </form>
                @endif
            </div>
        @endif

        {{-- Crédit signé. --}}
        @if ($plan->isInDefault())
            <section class="rounded-field border border-red-200 bg-red-50 p-4 text-sm text-red-800">
                <h2 class="text-base font-semibold">Client en défaut</h2>
                <p class="mt-1 tabular">{{ $overdue->count() }} {{ $overdue->count() > 1 ? 'échéances impayées, la plus ancienne' : 'échéance impayée' }} depuis {{ $plan->daysLate() }} jours.</p>
                @if ($end = $plan->noticeEndsOn())
                    <p class="mt-1 font-medium">Mise en demeure envoyée le {{ $plan->formal_notice_at->format('d/m/Y') }}. {{ $end->isBefore(today()) ? 'Délai terminé depuis le' : 'Le client a jusqu\'au' }} {{ $end->format('d/m/Y') }}{{ $end->isBefore(today()) ? '' : ' pour payer' }}.</p>
                    @if ($end->isBefore(today()))
                        <p class="mt-1">La boutique peut exiger tout le solde restant dû : cherchez d'abord un accord avec le client, sinon saisissez le juge. Elle ne reprend pas le téléphone.</p>
                    @endif
                @endif
                @if (RecordFormalNotice::allowed($user, $plan))
                    <form method="POST" action="{{ route('credits.notice', $plan) }}" target="_blank" class="mt-3" onsubmit="setTimeout(() => location.reload(), 1500)">
                        @csrf<button class="btn-danger w-full sm:w-auto">{{ $end ? 'Renvoyer la mise en demeure' : 'Envoyer la mise en demeure (WhatsApp)' }}</button>
                    </form>
                @endif
            </section>
        @endif

        @if ($plan->inWithdrawalPeriod())
            <section class="rounded-field border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900">
                <h2 class="text-base font-semibold">Délai de rétractation jusqu'au {{ $plan->withdrawal_ends_on->format('d/m/Y') }} inclus</h2>
                <p class="mt-1">N'encaissez rien avant la fin de ce délai : la loi l'interdit.</p>
                @if ($canWithdraw)
                    <form method="POST" action="{{ route('credits.withdraw', $plan) }}" class="mt-3 flex flex-col gap-3 sm:flex-row sm:items-end" onsubmit="return confirm('Le client rend le téléphone et reprend son acompte ?')">
                        @csrf @method('PATCH')
                        @include('credits._place', ['id' => 'withdraw-place', 'options' => $places(fn ($place) => WithdrawCredit::allowed($user, $sale, $place))])
                        <button class="btn-danger">Le client se rétracte</button>
                    </form>
                @else
                    <p class="mt-1">Si le client change d'avis, appelez le gérant ou le patron.</p>
                @endif
            </section>
        @endif

        @if ($canPay)
            <section class="rounded-field border border-slate-200 bg-white p-4">
                <h2 class="mb-3 text-base font-semibold text-slate-900">Encaisser un paiement</h2>
                <script type="application/json" id="pay-config">{!! $json([
                    'amount' => (string) old('amount', $plan->isLate() ? $plan->overdueAmount() : $next?->remaining()),
                    'oldPayments' => $oldPayments,
                    'errors' => (object) $bag->only(old('idempotency_key') ? $bag->keys()->all() : [])->all(),
                ]) !!}</script>
                <form method="POST" action="{{ route('credits.pay', $plan) }}" novalidate class="space-y-4"
                      x-data="creditPaymentForm(JSON.parse(document.getElementById('pay-config').textContent))" @submit="sending = true">
                    @csrf
                    <input type="hidden" name="idempotency_key" value="{{ old('idempotency_key', (string) \Illuminate\Support\Str::uuid()) }}">
                    <div>
                        <label for="f-credit-amount" class="field-label">Montant reçu (FCFA)</label>
                        <input id="f-credit-amount" name="amount" type="number" min="1" max="{{ $plan->owed() }}" step="1" inputmode="numeric" class="field-input tabular" x-model="amount">
                        <p class="field-error" x-show="err('amount')" x-text="err('amount')"></p>
                        <div class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-sm font-semibold text-primary">
                            @if ($plan->isLate())<button type="button" class="cursor-pointer py-1 tabular hover:underline" @click="amount = '{{ $plan->overdueAmount() }}'">Tout le retard : {{ fcfa($plan->overdueAmount()) }}</button>@endif
                            <button type="button" class="cursor-pointer py-1 tabular hover:underline" @click="amount = '{{ $plan->owed() }}'">Tout solder : {{ fcfa($plan->owed()) }}</button>
                        </div>
                    </div>
                    @include('sales._payments')
                    <button type="submit" class="btn-primary w-full sm:w-auto" :disabled="sending">Encaisser</button>
                </form>
            </section>
        @endif

        @if ($plan->isRunning())
            <section class="rounded-field border border-slate-200 bg-white p-4">
                <h2 class="mb-1 text-base font-semibold text-slate-900">Relancer</h2>
                <p class="mb-3 text-sm text-slate-600">WhatsApp s'ouvre avec le message prêt : relisez-le et envoyez-le. Celui de la référence ne parle pas d'argent.</p>
                <div class="flex flex-col gap-3 sm:flex-row">
                    <a href="{{ CreditMessages::link($plan->customer->phone, CreditMessages::reminder($plan)) }}" target="_blank" rel="noopener" class="{{ $plan->isLate() ? 'btn-primary' : 'btn-secondary' }}">WhatsApp au client</a>
                    @if ($plan->isLate())
                        <a href="{{ CreditMessages::link($plan->reference_phone, CreditMessages::reference($plan)) }}" target="_blank" rel="noopener" class="btn-secondary">Contacter la référence</a>
                    @endif
                </div>
            </section>
        @endif

        @if ($plan->signed_at)
            <div class="flex flex-col flex-wrap gap-3 sm:flex-row">
                @if ($plan->state === CreditState::Solde)<a href="{{ route('credits.settled', $plan) }}" target="_blank" class="btn-primary">Attestation de fin de paiement</a>@endif
                <a href="{{ route('ventes.ticket', $sale) }}" target="_blank" class="btn-secondary">Reçu de l'acompte</a>
                <a href="{{ route('ventes.show', $sale) }}" class="btn-secondary">{{ CancelSale::allowed($user, $sale) ? 'Vente, SAV et annulation' : 'Vente et SAV' }}</a>
            </div>
        @endif
    </div>

    @if ($plan->installments->isNotEmpty())
        <h2 class="mb-3 text-base font-semibold text-slate-900">Échéancier</h2>
        <ul class="mb-6 max-h-[36rem] divide-y divide-slate-100 overflow-y-auto rounded-field border border-slate-200 bg-white text-sm">
            @foreach ($plan->installments as $installment)
                @php $penalty = $plan->isRunning() ? $plan->penaltyOf($installment) : 0; $isLate = $plan->isRunning() && $installment->isOverdue(); @endphp
                <li class="px-4 py-3">
                    <div class="flex items-center gap-3">
                        <span class="w-7 shrink-0 text-slate-500 tabular">{{ $installment->position }}</span>
                        <div class="min-w-0 flex-1">
                            <p class="font-medium text-slate-900 tabular">{{ $installment->due_on->format('d/m/Y') }}</p>
                            <p @class(['text-xs tabular', 'font-medium text-red-700' => $isLate, 'text-slate-500' => ! $isLate])>
                                {{ $plan->isRunning() || $installment->remaining() === 0 ? $installment->statusLabel() : ($preparing ? 'Prévue' : 'Plus due') }}@if ($installment->paid_amount > 0 && $installment->remaining() > 0) · {{ fcfa($installment->paid_amount) }} payés @endif
                                @if ($installment->penalty_paid > 0) · pénalité payée {{ fcfa($installment->penalty_paid) }}@endif
                            </p>
                        </div>
                        <div class="text-right">
                            <p class="font-medium text-slate-900 tabular">{{ fcfa($installment->amount) }}</p>
                            @if ($penalty > 0)<p class="text-xs text-red-700 tabular">+ {{ fcfa($penalty) }} de pénalité</p>@endif
                        </div>
                    </div>
                    @if ($penalty > 0 && $user->isPatron())
                        <details class="mt-2 pl-10">
                            <summary class="cursor-pointer text-sm font-semibold text-primary">Réduire la pénalité</summary>
                            <form method="POST" action="{{ route('credits.waive', [$plan, $installment]) }}" class="mt-2 flex flex-col gap-3 sm:flex-row sm:items-end">
                                @csrf @method('PATCH')
                                <div>
                                    <label for="w-amount-{{ $installment->id }}" class="field-label">Montant enlevé (FCFA)</label>
                                    <input id="w-amount-{{ $installment->id }}" name="amount" type="number" min="1" max="{{ $penalty }}" step="1" inputmode="numeric" class="field-input tabular" value="{{ $penalty }}" required>
                                </div>
                                <div class="flex-1">
                                    <label for="w-reason-{{ $installment->id }}" class="field-label">Motif</label>
                                    <input id="w-reason-{{ $installment->id }}" name="reason" class="field-input" maxlength="255" autocomplete="off" required>
                                </div>
                                <button class="btn-secondary">Réduire</button>
                            </form>
                        </details>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif

    @if ($plan->creditPayments->isNotEmpty())
        <h2 class="mb-3 text-base font-semibold text-slate-900">Paiements des échéances</h2>
        <ul class="mb-6 divide-y divide-slate-100 rounded-field border border-slate-200 bg-white text-sm">
            @foreach ($plan->creditPayments->reverse() as $payment)
                <li class="px-4 py-3">
                    <div class="flex items-center gap-3">
                        <div class="min-w-0 flex-1">
                            <p class="font-medium text-slate-900">{{ $payment->number }}@if ($payment->isCancellation()) · Annulation @elseif ($payment->cancellation) · <span class="text-red-700">Annulé</span>@endif</p>
                            <p class="mt-0.5 text-xs text-slate-500 tabular">{{ $payment->created_at->format('d/m/Y H:i') }} · {{ $payment->payments->map(fn ($p) => $p->network?->label() ?? $p->method->label())->implode(', ') }} · {{ $payment->user?->name }}@if ($payment->penalty !== 0) · dont pénalité {{ fcfa(abs($payment->penalty)) }}@endif</p>
                            @if ($payment->reason)<p class="mt-0.5 text-xs text-slate-600">{{ $payment->reason }}</p>@endif
                        </div>
                        <p class="tabular text-slate-900">{{ $payment->amount < 0 ? '− ' : '' }}{{ fcfa(abs($payment->amount)) }}</p>
                    </div>
                    <div class="mt-1 flex flex-wrap gap-x-4 text-sm font-semibold text-primary">
                        <a href="{{ route('credits.payments.ticket', [$plan, $payment]) }}" target="_blank" class="py-1 hover:underline">Ticket</a>
                        <a href="{{ route('credits.payments.pdf', [$plan, $payment]) }}" target="_blank" class="py-1 hover:underline">PDF A5</a>
                    </div>
                    @if (CancelCreditPayment::allowed($user, $payment))
                        <details class="mt-1">
                            <summary class="cursor-pointer text-sm font-semibold text-red-700">Annuler ce paiement</summary>
                            <form method="POST" action="{{ route('credits.payments.cancel', [$plan, $payment]) }}" class="mt-2 flex flex-col gap-3 sm:flex-row sm:items-end">
                                @csrf @method('PATCH')
                                <div class="flex-1">
                                    <label for="c-reason" class="field-label">Motif</label>
                                    <input id="c-reason" name="reason" class="field-input" maxlength="255" autocomplete="off" required>
                                </div>
                                @include('credits._place', ['id' => 'c-place', 'options' => CashPlace::cases()])
                                <button class="btn-danger">Annuler le paiement</button>
                            </form>
                        </details>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif

    <h2 class="mb-3 text-base font-semibold text-slate-900">Client et contrat</h2>
    <dl class="mb-6 divide-y divide-slate-100 rounded-field border border-slate-200 bg-white text-sm">
        <div class="flex justify-between gap-4 px-4 py-3"><dt class="text-slate-500">Client</dt><dd class="text-right"><a href="{{ route('clients.show', $plan->customer) }}" class="font-medium text-primary hover:underline">{{ $plan->customer->name }}</a><br><span class="tabular text-slate-900">{{ \App\Support\Phone::format($plan->customer->phone) }}</span></dd></div>
        <div class="flex justify-between gap-4 px-4 py-3"><dt class="text-slate-500">Personne de référence</dt><dd class="text-right text-slate-900">{{ $plan->reference_name }} ({{ $plan->reference_link }})<br><span class="tabular">{{ \App\Support\Phone::format($plan->reference_phone) }}</span></dd></div>
        @if ($seesPapers)
            <div class="flex justify-between gap-4 px-4 py-3"><dt class="text-slate-500">Pièce d'identité</dt><dd class="text-right text-slate-900">{{ $plan->identity->type->label() }} n° {{ $plan->identity->number }}<br><a href="{{ route('pieces.photo', $plan->identity) }}" target="_blank" class="font-medium text-primary hover:underline">Voir la photo</a></dd></div>
            @if ($plan->contract && ($plan->signed_at || $plan->isContractOfToday()) && $plan->state !== CreditState::Abandonne)
                <div class="flex justify-between gap-4 px-4 py-3"><dt class="text-slate-500">Contrat</dt><dd class="text-right"><a href="{{ route('credits.contract', $plan) }}" target="_blank" class="font-medium text-primary hover:underline">PDF</a>@foreach ($plan->signed_photos ?? [] as $i => $path) · <a href="{{ route('credits.signed-photo', [$plan, $i]) }}" target="_blank" class="font-medium text-primary hover:underline">photo {{ $i + 1 }}</a>@endforeach</dd></div>
            @endif
        @endif
        @if ($plan->signed_at)
            <div class="flex justify-between gap-4 px-4 py-3"><dt class="text-slate-500">Signé le</dt><dd class="tabular text-slate-900">{{ $plan->signed_at->format('d/m/Y H:i') }}</dd></div>
            <div class="flex justify-between gap-4 px-4 py-3"><dt class="text-slate-500">Pénalité de retard</dt><dd class="text-right text-slate-900">{{ \App\Support\CreditContract::penaltyText($plan->penaltyTerms()) }}, après {{ $plan->penalty_grace_days }} jour{{ $plan->penalty_grace_days > 1 ? 's' : '' }} de grâce</dd></div>
        @endif
        @if ($plan->patronApprover)<div class="flex justify-between gap-4 px-4 py-3"><dt class="text-slate-500">Accordé malgré un retard par</dt><dd class="text-slate-900">{{ $plan->patronApprover->name }}</dd></div>@endif
    </dl>

    @if ($history->isNotEmpty())
        <h2 class="mb-3 text-base font-semibold text-slate-900">Historique</h2>
        <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white text-sm">
            @foreach ($history as $entry)
                <li class="px-4 py-3">
                    <p class="font-medium text-slate-900">{{ $entry->description }}</p>
                    <p class="mt-0.5 text-xs text-slate-500 tabular">{{ $entry->created_at->format('d/m/Y H:i') }}@if ($entry->causer) · {{ $entry->causer->name }}@endif</p>
                    <p class="mt-0.5 text-xs text-slate-600 tabular">{{ collect(\App\Support\ActivityPresenter::changes($entry->log_name, $entry->properties->except('number')->toArray(), $entry->shop_id))->map(fn ($r) => $r['label'].' : '.($r['old'] !== '' ? $r['old'].' → ' : '').$r['new'])->implode(' · ') }}</p>
                </li>
            @endforeach
        </ul>
    @endif
</x-layouts.app>
