<x-layouts.app :title="$supplier->name">
    <x-page-header :title="$supplier->name" :back="route('fournisseurs.index')" :subtitle="$supplier->isArchived() ? 'Fiche archivée' : null">
        @can('fournisseurs.gerer')
            <x-slot:actions>
                <a href="{{ route('fournisseurs.edit', $supplier) }}" class="btn-secondary">Modifier</a>
            </x-slot:actions>
        @endcan
    </x-page-header>

    @if ($supplier->phone)
        <div class="mb-4 flex gap-3">
            <a href="tel:{{ $supplier->phone }}" class="btn-secondary flex-1 sm:flex-none"><x-icon name="phone" />Appeler</a>
            <a href="https://wa.me/225{{ $supplier->phone }}" target="_blank" rel="noopener" class="btn-secondary flex-1 sm:flex-none">WhatsApp</a>
        </div>
    @endif

    @if ($showMoney)
        <section class="mb-6" aria-labelledby="compte">
            <h2 id="compte" class="mb-3 text-base font-semibold text-slate-900">Compte</h2>
            @forelse ($accounts as $account)
                <div class="mb-3 rounded-field border border-slate-200 bg-white p-4">
                    @if ($showShop)<p class="mb-2 text-sm font-semibold text-slate-900">{{ $account->shop->displayName() }}</p>@endif
                    <dl class="space-y-1 text-sm">
                        <div class="flex justify-between gap-3"><dt class="text-slate-500">Reste dû</dt><dd class="font-semibold text-slate-900 tabular">{{ fcfa((int) $account->due) }}</dd></div>
                        @if ($account->late > 0)
                            <div class="flex justify-between gap-3 text-red-700"><dt>dont en retard</dt><dd class="font-medium tabular">{{ fcfa((int) $account->late) }}</dd></div>
                        @endif
                        @if ($account->credit > 0)
                            <div class="flex justify-between gap-3"><dt class="text-slate-500">Avoir disponible</dt><dd class="font-semibold text-green-800 tabular">{{ fcfa((int) $account->credit) }}</dd></div>
                        @endif
                    </dl>
                    @if ($canPay && $account->due > 0)
                        <a href="{{ route('fournisseurs.paiements.create', [$supplier, ...($showShop ? ['boutique' => $account->shop_id] : [])]) }}" class="btn-primary mt-3 w-full sm:w-auto">Payer</a>
                    @endif
                    @if ($canPay && $account->credit > 0)
                        <a href="{{ route('fournisseurs.avoir.create', [$supplier, ...($showShop ? ['boutique' => $account->shop_id] : [])]) }}" class="btn-secondary mt-3 w-full sm:w-auto">Avoir remboursé en argent</a>
                    @endif
                </div>
            @empty
                <p class="rounded-field border border-slate-200 bg-white px-4 py-3 text-sm text-slate-600">Rien à payer, aucun avoir.</p>
            @endforelse
        </section>
    @endif

    @if ($purchases->isNotEmpty())
        <section class="mb-6" aria-labelledby="factures">
            <h2 id="factures" class="mb-3 text-base font-semibold text-slate-900">Factures <span class="font-normal text-slate-500">({{ $purchases->total() }})</span></h2>
            @include('purchases._list', ['withSupplier' => false])
            <div class="mt-4">{{ $purchases->links() }}</div>
        </section>
    @endif

    @if ($payments?->isNotEmpty())
        <section class="mb-6" aria-labelledby="paiements">
            <h2 id="paiements" class="mb-3 text-base font-semibold text-slate-900">Paiements</h2>
            <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
                @foreach ($payments as $payment)
                    <li>
                        <a href="{{ route('paiements-fournisseur.show', $payment) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
                            <div class="min-w-0 flex-1">
                                <p class="text-sm font-medium text-slate-900">{{ $payment->kind->label() }}@if ($payment->cancellation) <span class="font-normal text-red-700">· annulé</span>@endif</p>
                                <p class="mt-0.5 text-xs text-slate-500 tabular">{{ $payment->paid_on->format('d/m/Y') }} · {{ $payment->placeLabel() }}, {{ $payment->bucket->label() }}@if ($payment->user) · {{ $payment->user->name }}@endif @if ($showShop) · {{ $payment->shop->displayName() }}@endif</p>
                            </div>
                            <span @class(['shrink-0 text-sm font-medium tabular', 'text-slate-900' => ! $payment->cancellation, 'text-slate-500 line-through' => $payment->cancellation])>{{ fcfa($payment->amount) }}</span>
                            <x-icon name="chevron-right" class="size-4 text-slate-400" />
                        </a>
                    </li>
                @endforeach
            </ul>
            <div class="mt-4">{{ $payments->links() }}</div>
        </section>
    @endif

    @if ($returns)
        <section class="mb-6" aria-labelledby="retours">
            <h2 id="retours" class="mb-3 text-base font-semibold text-slate-900">Retours</h2>
            @if ($returns->isNotEmpty())
                @include('supplier-returns._list', ['withSupplier' => false])
                <div class="mt-4">{{ $returns->links() }}</div>
            @endif
            @unless ($supplier->isArchived())
                <a href="{{ route('retours-fournisseur.create', ['fournisseur' => $supplier->id]) }}" @class(['btn-secondary w-full sm:w-auto', 'mt-3' => $returns->isNotEmpty()])>Nouveau retour</a>
            @endunless
        </section>
    @endif

    <h2 class="mb-3 text-base font-semibold text-slate-900">Coordonnées</h2>
    <dl class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white text-sm">
        @foreach ([
            'Personne à contacter' => $supplier->contact_name,
            'Téléphone' => \App\Support\Phone::format($supplier->phone),
            'Second téléphone' => \App\Support\Phone::format($supplier->phone2),
            'Ville' => $supplier->city,
            'Adresse' => $supplier->address,
            'Délai de paiement' => $supplier->payment_terms_days ? $supplier->payment_terms_days.' jours' : 'Comptant',
            'Garantie' => $supplier->warranty_days ? $supplier->warranty_days.' jours' : 'Sans garantie',
        ] as $label => $value)
            <div class="flex justify-between gap-4 px-4 py-3"><dt class="text-slate-500">{{ $label }}</dt><dd class="tabular text-right text-slate-900">{{ $value ?: '—' }}</dd></div>
        @endforeach
        @if ($supplier->note)
            <div class="px-4 py-3"><dt class="text-slate-500">Note</dt><dd class="mt-1 whitespace-pre-line text-slate-900">{{ $supplier->note }}</dd></div>
        @endif
    </dl>

    @if (auth()->user()->isPatron())
        <form method="POST" action="{{ $supplier->isArchived() ? route('fournisseurs.restore', $supplier) : route('fournisseurs.archive', $supplier) }}" class="mt-6">
            @csrf @method('PATCH')
            <button type="submit" class="btn-secondary">{{ $supplier->isArchived() ? 'Réactiver la fiche' : 'Archiver la fiche' }}</button>
        </form>
    @endif
</x-layouts.app>
