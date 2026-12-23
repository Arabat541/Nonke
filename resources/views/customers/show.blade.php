<x-layouts.app :title="$customer->name">
    <x-page-header :title="$customer->name" :back="route('clients.index')" :subtitle="$customer->isArchived() ? 'Fiche archivée' : $customer->level->label()">
        <x-slot:actions>
            <a href="{{ route('clients.edit', $customer) }}" class="btn-secondary">Modifier</a>
        </x-slot:actions>
    </x-page-header>

    <dl class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white text-sm">
        <div class="flex justify-between gap-4 px-4 py-3"><dt class="text-slate-500">Téléphone</dt><dd class="tabular font-medium text-slate-900">{{ \App\Support\Phone::format($customer->phone) }}</dd></div>
        <div class="flex justify-between gap-4 px-4 py-3"><dt class="text-slate-500">Adresse</dt><dd class="text-right text-slate-900">{{ $customer->address ?: '—' }}</dd></div>
        <div class="flex justify-between gap-4 px-4 py-3"><dt class="text-slate-500">Boutique d'origine</dt><dd class="text-slate-900">{{ $customer->originShop?->displayName() ?? '—' }}</dd></div>
    </dl>

    <h2 class="mb-3 mt-6 text-base font-semibold text-slate-900">Achats</h2>
    @if ($sales->isEmpty())
        <div class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-6 text-center text-sm text-slate-600">{{ app(\App\Support\ShopContext::class)->shopId() === null ? 'Aucun achat.' : 'Aucun achat dans cette boutique.' }}</div>
    @else
        <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
            @foreach ($sales as $sale)
                <li>
                    <a href="{{ route('ventes.show', $sale) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium text-slate-900">{{ $sale->displayNumber() }}@if ($sale->tradeIn) <x-sales.trade-badge />@endif</p>
                            <p class="mt-0.5 truncate text-xs text-slate-500 tabular">{{ ($sale->paid_at ?? $sale->created_at)->format('d/m/Y H:i') }}@if (auth()->user()->isPatron()) · {{ $sale->shop->displayName() }}@endif</p>
                        </div>
                        <div class="text-right">
                            <p class="text-sm font-medium tabular text-slate-900">{{ fcfa($sale->total) }}</p>
                            <x-sales.status :sale="$sale" />
                        </div>
                        <x-icon name="chevron-right" class="size-4 text-slate-400" />
                    </a>
                </li>
            @endforeach
        </ul>
        <div class="mt-4">{{ $sales->links() }}</div>
    @endif

    @if (auth()->user()->isPatron())
        <form method="POST" action="{{ $customer->isArchived() ? route('clients.restore', $customer) : route('clients.archive', $customer) }}" class="mt-6">
            @csrf @method('PATCH')
            <button type="submit" class="btn-secondary">{{ $customer->isArchived() ? 'Réactiver la fiche' : 'Archiver la fiche' }}</button>
        </form>
    @endif
</x-layouts.app>
