<x-layouts.app title="Avoir remboursé">
    <x-page-header title="Avoir remboursé" :back="route('fournisseurs.show', $supplier)" :subtitle="$supplier->name.' rend en argent tout ou partie de son avoir.'" />

    @if ($accounts === [])
        @if ($errors->any())<div role="alert" class="mb-4 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $errors->first() }}</div>@endif
        @if ($gone)<div role="alert" class="mb-4 rounded-field border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">{{ $gone }}</div>@endif
        <div class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center text-sm font-medium text-slate-900">Aucun avoir disponible chez ce fournisseur.</div>
    @else
        @include('suppliers._money', [
            'action' => route('fournisseurs.avoir.store', $supplier), 'choosesPurchase' => false,
            'amountLabel' => 'Montant reçu', 'placeLabel' => 'Reçu dans', 'submit' => 'Enregistrer le remboursement',
        ])
    @endif
</x-layouts.app>
