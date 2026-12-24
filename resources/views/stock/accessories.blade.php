<x-layouts.app title="Stock · Accessoires">
    <x-page-header title="Stock">
        <x-slot:actions>@include('stock._new', ['active' => 'accessories'])</x-slot:actions>
    </x-page-header>
    @include('stock._tabs', ['active' => 'accessories'])

    <form method="GET" action="{{ route('stock.accessories') }}" class="mb-4 rounded-field border border-slate-200 bg-white p-3">
        <div class="flex gap-2">
            <label for="f-q" class="sr-only">Rechercher un accessoire</label>
            <input id="f-q" name="q" value="{{ $filters['q'] }}" class="field-input min-w-0 flex-1" placeholder="Nom de l'accessoire" autocomplete="off">
            <button class="btn-secondary shrink-0">Chercher</button>
        </div>
        <label class="mt-2 flex h-11 w-fit cursor-pointer items-center gap-2 text-sm text-slate-700">
            <input type="checkbox" name="sous_seuil" value="1" class="size-5 accent-primary" @checked($filters['sous_seuil']) onchange="this.form.submit()"> Seulement sous le seuil
        </label>
    </form>

    @if ($products->isEmpty())
        <div class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center">
            <p class="text-sm font-medium text-slate-900">Aucun accessoire.</p>
            <p class="mt-1 text-sm text-slate-600">{{ array_filter($filters) ? 'Aucun accessoire ne correspond à ces filtres.' : 'Les accessoires entrent en stock par une facture fournisseur.' }}</p>
        </div>
    @else
        <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
            @foreach ($products as $p)
                <li>
                    <a href="{{ route('accessoires-stock.show', $p) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-medium text-slate-900">{{ $p->accessory->name }}</p>
                            <p class="mt-0.5 text-xs text-slate-500">
                                <span class="tabular">{{ $p->quantity }}</span> en stock
                                @if ($p->isBelowThreshold())
                                    · <span class="font-semibold text-amber-800">Sous le seuil ({{ $p->alert_threshold }})</span>
                                @endif
                                @if ($showShop) · {{ $p->shop->displayName() }}@endif
                                @if ($showCosts) · coût moyen <span class="tabular">{{ fcfa($p->average_cost) }}</span>@endif
                            </p>
                        </div>
                        <span @class(['shrink-0 text-sm tabular', 'font-semibold text-slate-900' => $p->sale_price !== null, 'text-amber-800' => $p->sale_price === null])>
                            {{ $p->sale_price !== null ? fcfa($p->sale_price) : 'Sans prix' }}
                        </span>
                        <x-icon name="chevron-right" class="size-4 text-slate-400" />
                    </a>
                </li>
            @endforeach
        </ul>
        <div class="mt-4">{{ $products->links() }}</div>
    @endif
</x-layouts.app>
