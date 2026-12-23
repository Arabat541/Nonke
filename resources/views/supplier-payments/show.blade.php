@php
    $isRefund = $payment->kind === \App\Enums\SupplierPaymentKind::RemboursementAvoir;
    $isCancellation = $payment->kind === \App\Enums\SupplierPaymentKind::Annulation;
    $title = $isCancellation ? 'Annulation d\'un '.($payment->cancelled->kind === \App\Enums\SupplierPaymentKind::Paiement ? 'paiement' : 'remboursement') : ($isRefund ? 'Avoir remboursé' : 'Paiement fournisseur');
@endphp
<x-layouts.app :title="$title">
    <x-page-header :title="$title" :back="route('fournisseurs.show', $payment->supplier)" :subtitle="$payment->supplier->name" />

    {{-- Refus d'une annulation (déjà faite, argent insuffisant) : visible même quand le formulaire a disparu. --}}
    @foreach (['payment', 'amount'] as $key)
        @error($key)<div role="alert" class="mb-4 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>@enderror
    @endforeach

    @if ($payment->cancellation)
        <div class="mb-4 rounded-field border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            {{ $isRefund ? 'Remboursement annulé' : 'Paiement annulé' }} le {{ $payment->cancellation->paid_on->format('d/m/Y') }}.
            <a href="{{ route('paiements-fournisseur.show', $payment->cancellation) }}" class="font-semibold underline">Voir l'annulation</a>
        </div>
    @endif

    <dl class="mb-6 grid grid-cols-2 gap-3 rounded-field border border-slate-200 bg-white p-4 text-sm sm:grid-cols-3">
        <div class="col-span-2 sm:col-span-3"><dt class="text-slate-500">Montant</dt><dd class="text-xl font-semibold text-slate-900 tabular">{{ fcfa($payment->amount) }}</dd></div>
        <div><dt class="text-slate-500">Date</dt><dd class="font-medium text-slate-900 tabular">{{ $payment->paid_on->format('d/m/Y') }}</dd></div>
        <div><dt class="text-slate-500">Lieu</dt><dd class="font-medium text-slate-900">{{ $payment->placeLabel() }}</dd></div>
        @if ($payment->bucket)
            <div><dt class="text-slate-500">Moyen</dt><dd class="font-medium text-slate-900">{{ $payment->bucket->label() }}</dd></div>
        @endif
        @if ($payment->reference)
            <div><dt class="text-slate-500">Référence</dt><dd class="break-words font-medium text-slate-900 tabular">{{ $payment->reference }}</dd></div>
        @endif
        <div><dt class="text-slate-500">Boutique</dt><dd class="font-medium text-slate-900">{{ $payment->shop->displayName() }}</dd></div>
        <div><dt class="text-slate-500">Saisi par</dt><dd class="font-medium text-slate-900">{{ $payment->user?->name ?? '—' }}@if ($payment->created_at)<span class="block text-xs font-normal text-slate-500 tabular">{{ $payment->created_at->format('d/m/Y H:i') }}</span>@endif</dd></div>
        @if ($payment->note)
            <div class="col-span-2 sm:col-span-3"><dt class="text-slate-500">{{ $isCancellation ? 'Motif' : 'Note' }}</dt><dd class="break-words text-slate-900">{{ $payment->note }}</dd></div>
        @endif
        @if ($payment->cancelled)
            <div class="col-span-2 sm:col-span-3"><a href="{{ route('paiements-fournisseur.show', $payment->cancelled) }}" class="font-semibold text-primary hover:underline">Voir l'opération annulée</a></div>
        @endif
    </dl>

    @if ($entries->isNotEmpty())
        <h2 class="mb-3 text-base font-semibold text-slate-900">{{ $isCancellation ? 'Factures concernées' : 'Factures réglées' }}</h2>
        <ul class="mb-6 divide-y divide-slate-100 rounded-field border border-slate-200 bg-white text-sm">
            @foreach ($entries as $entry)
                <li>
                    <a href="{{ route('arrivages.show', $entry->purchase) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
                        <span class="min-w-0 flex-1 truncate font-medium text-slate-900">{{ $entry->purchase->displayNumber() }} <span class="font-normal text-slate-500 tabular">· {{ $entry->purchase->purchased_on->format('d/m/Y') }}</span></span>
                        <span class="tabular text-slate-900">{{ fcfa(abs($entry->amount)) }}</span>
                        <x-icon name="chevron-right" class="size-4 text-slate-400" />
                    </a>
                </li>
            @endforeach
        </ul>
    @endif

    @if ($canCancel)
        @php $label = $isRefund ? 'Annuler ce remboursement' : 'Annuler ce paiement'; @endphp
        <details class="rounded-field border border-slate-200 bg-white p-4" @if ($errors->any()) open @endif>
            <summary class="cursor-pointer text-sm font-semibold text-red-700">{{ $label }}</summary>
            <form method="POST" action="{{ route('paiements-fournisseur.cancel', $payment) }}" class="mt-4 space-y-4" x-data="{ sending: false }" @submit="sending = true">
                @csrf @method('PATCH')
                @if ($payment->cashMovement)
                    <div>
                        <label for="f-place" class="field-label">{{ $isRefund ? 'Argent repris dans' : 'Argent rendu dans' }}</label>
                        <select id="f-place" name="place" class="field-input" required>
                            @foreach (\App\Enums\CashPlace::cases() as $place)
                                <option value="{{ $place->value }}" @selected(old('place', $payment->cashMovement->place->value) === $place->value)>{{ $place->label() }}</option>
                            @endforeach
                        </select>
                        @error('place')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                @else
                    <p class="text-sm text-slate-600">{{ $payment->source->label() }} : la caisse ne change pas.</p>
                @endif
                <x-field name="reason" label="Motif" maxlength="255" :required="true" autocomplete="off" />
                <button type="submit" class="btn-danger w-full sm:w-auto" :disabled="sending">Confirmer l'annulation</button>
            </form>
        </details>
    @endif
</x-layouts.app>
