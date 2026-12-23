<div class="mb-4 flex items-center justify-between gap-3">
    <nav class="flex min-w-0 overflow-x-auto rounded-field border border-slate-200 bg-white p-1" aria-label="Type de stock">
        <a href="{{ route('stock.devices') }}" @class(['flex h-10 shrink-0 items-center rounded px-2.5 text-sm font-medium sm:px-4', 'bg-primary text-white' => $active === 'devices', 'text-slate-700 hover:bg-slate-50' => $active !== 'devices'])
           @if ($active === 'devices') aria-current="page" @endif>
            Appareils <span class="ml-1.5 tabular opacity-80">{{ $counts['devices'] }}</span>
        </a>
        <a href="{{ route('stock.accessories') }}" @class(['flex h-10 shrink-0 items-center rounded px-2.5 text-sm font-medium sm:px-4', 'bg-primary text-white' => $active === 'accessories', 'text-slate-700 hover:bg-slate-50' => $active !== 'accessories'])
           @if ($active === 'accessories') aria-current="page" @endif>
            Accessoires
            @if ($counts['below'] > 0)
                <span class="ml-1.5 rounded bg-amber-100 px-1.5 text-xs font-semibold text-amber-900 tabular" title="Sous le seuil d'alerte">{{ $counts['below'] }}</span>
            @endif
        </a>
        @if (\App\Support\SupplierAccess::seesSuppliers(auth()->user()))
            <a href="{{ route('arrivages.index') }}" @class(['flex h-10 shrink-0 items-center rounded px-2.5 text-sm font-medium sm:px-4', 'bg-primary text-white' => $active === 'purchases', 'text-slate-700 hover:bg-slate-50' => $active !== 'purchases'])
               @if ($active === 'purchases') aria-current="page" @endif><span class="sm:hidden">Factures</span><span class="hidden sm:inline">Factures fournisseurs</span></a>
        @endif
    </nav>
    @can('stock.acheter')
        <a href="{{ route('arrivages.create') }}" class="btn-primary shrink-0 px-3 sm:px-5" aria-label="Nouvelle facture"><x-icon name="plus" /><span class="hidden sm:inline">Nouvelle facture</span></a>
    @endcan
</div>
