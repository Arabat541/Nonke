<x-layouts.app title="Ventes">
    <x-page-header title="Ventes" subtitle="Ventes au comptant, trocs et crédits de la boutique.">
        <x-slot:actions>
            <a href="{{ route('ventes.create') }}" class="btn-primary px-3 sm:px-5" aria-label="Nouvelle vente"><x-icon name="plus" /><span class="hidden sm:inline">Nouvelle vente</span></a>
        </x-slot:actions>
    </x-page-header>

    <nav class="mb-4 flex gap-1 overflow-x-auto rounded-field border border-slate-200 bg-white p-1" aria-label="Onglets">
        @foreach ($tabs as $key => $label)
            <a href="{{ route('ventes.index', ['onglet' => $key]) }}" @class(['flex h-10 shrink-0 items-center rounded px-4 text-sm font-medium', 'bg-primary text-white' => $tab === $key, 'text-slate-700 hover:bg-slate-50' => $tab !== $key])
               @if ($tab === $key) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>

    @if ($tab === 'toutes')
        <form method="GET" action="{{ route('ventes.index') }}" class="mb-4 grid gap-3 rounded-field border border-slate-200 bg-white p-4 sm:grid-cols-5 sm:items-end">
            <input type="hidden" name="onglet" value="toutes">
            <div>
                <label for="f-type" class="field-label">Type</label>
                <select id="f-type" name="type" class="field-input">
                    @foreach (['' => 'Tous', 'vente' => 'Ventes', 'troc' => 'Trocs', 'credit' => 'Crédits'] as $value => $label)
                        <option value="{{ $value }}" @selected(($filters['type'] ?? '') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="f-statut" class="field-label">Statut</label>
                <select id="f-statut" name="statut" class="field-input">
                    <option value="">Tous</option>
                    @foreach (\App\Enums\SaleStatus::cases() as $status)
                        <option value="{{ $status->value }}" @selected(($filters['statut'] ?? null) === $status->value)>{{ $status->label() }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="f-du" class="field-label">Du</label>
                <input id="f-du" type="date" name="du" value="{{ $filters['du'] ?? '' }}" class="field-input">
            </div>
            <div>
                <label for="f-au" class="field-label">Au</label>
                <input id="f-au" type="date" name="au" value="{{ $filters['au'] ?? '' }}" class="field-input">
            </div>
            <button class="btn-secondary">Filtrer</button>
        </form>
    @endif

    @if ($sales->isEmpty())
        <div class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center text-sm text-slate-600">Aucune vente ici.</div>
    @else
        <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
            @foreach ($sales as $sale)
                <li>
                    <a href="{{ route('ventes.show', $sale) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium text-slate-900">
                                {{ $sale->displayNumber() }}@if ($sale->tradeIn) <x-sales.trade-badge />@endif <span class="font-normal text-slate-500">· {{ $sale->items_count }} ligne{{ $sale->items_count > 1 ? 's' : '' }}</span>
                            </p>
                            <p class="mt-0.5 truncate text-xs text-slate-500">
                                {{ $sale->customer?->name ?? 'Sans client' }} · {{ $sale->seller?->name }} · {{ ($sale->paid_at ?? $sale->created_at)->format('d/m/Y H:i') }}@if ($showShop) · {{ $sale->shop->displayName() }}@endif
                            </p>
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
</x-layouts.app>
