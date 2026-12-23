<x-layouts.app title="Payer le fournisseur">
    <x-page-header title="Payer le fournisseur" :back="route('fournisseurs.show', $supplier)" :subtitle="$supplier->name" />

    @if ($accounts === [])
        {{-- Compte soldé pendant la saisie : le refus reste visible sans le formulaire. --}}
        @if ($errors->any())<div role="alert" class="mb-4 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $errors->first() }}</div>@endif
        @if ($gone)<div role="alert" class="mb-4 rounded-field border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">{{ $gone }}</div>@endif
        <div class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center text-sm font-medium text-slate-900">Rien à payer à ce fournisseur.</div>
    @else
        @include('suppliers._money', [
            'action' => route('fournisseurs.paiements.store', $supplier), 'choosesPurchase' => true,
            'amountLabel' => 'Montant payé', 'placeLabel' => 'Payé avec', 'submit' => 'Enregistrer le paiement',
        ])
    @endif
</x-layouts.app>
