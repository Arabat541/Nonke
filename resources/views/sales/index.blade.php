<x-layouts.app title="Ventes">
    <x-page-header title="Ventes" subtitle="Ventes au comptant, trocs et crédits de la boutique.">
        <x-slot:actions>
            <a href="{{ route('ventes.create') }}" class="btn-primary" aria-label="Nouvelle vente"><x-icon name="plus" /><span class="sm:hidden">Vente</span><span class="hidden sm:inline">Nouvelle vente</span></a>
        </x-slot:actions>
    </x-page-header>

    <x-tabs :tabs="$tabs" :current="$tab" route="ventes.index" />

    @if ($tab === 'toutes')
        <form method="GET" action="{{ route('ventes.index') }}" class="mb-4 grid grid-cols-2 gap-3 rounded-field border border-slate-200 bg-white p-4 sm:grid-cols-5 sm:items-end">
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
            <button class="btn-secondary col-span-2 sm:col-span-1">Filtrer</button>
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
                            <div class="flex flex-wrap items-center justify-between gap-x-3 text-sm font-medium text-slate-900">
                                <p>{{ $sale->displayNumber() }}@if ($sale->tradeIn) <x-sales.trade-badge />@endif</p>
                                <p class="tabular">{{ fcfa($sale->total) }}</p>
                            </div>
                            <div class="mt-1 flex flex-wrap items-center justify-between gap-x-3 gap-y-1.5">
                                <p class="text-xs text-slate-500">
                                    {{ $sale->customer?->name ?? 'Sans client' }} · {{ $sale->items_count }} ligne{{ $sale->items_count > 1 ? 's' : '' }} · {{ $sale->seller?->name }} · {{ ($sale->paid_at ?? $sale->created_at)->format('d/m/Y H:i') }}@if ($showShop) · {{ $sale->shop->displayName() }}@endif
                                </p>
                                <x-sales.status :sale="$sale" />
                            </div>
                        </div>
                        <x-icon name="chevron-right" class="size-4 text-slate-400" />
                    </a>
                </li>
            @endforeach
        </ul>
        <div class="mt-4">{{ $sales->links() }}</div>
    @endif
</x-layouts.app>
