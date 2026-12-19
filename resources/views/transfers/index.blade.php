<x-layouts.app title="Transferts">
    <x-page-header title="Transferts" subtitle="Appareils et accessoires envoyés d'une boutique à l'autre.">
        <x-slot:actions>
            <a href="{{ route('transferts.create') }}" class="btn-primary px-3 sm:px-5" aria-label="Nouveau transfert"><x-icon name="plus" /><span class="hidden sm:inline">Nouveau transfert</span></a>
        </x-slot:actions>
    </x-page-header>

    <nav class="mb-4 flex gap-1 overflow-x-auto rounded-field border border-slate-200 bg-white p-1" aria-label="Onglets">
        @foreach ($tabs as $key => $label)
            <a href="{{ route('transferts.index', ['onglet' => $key]) }}" @class(['flex h-10 shrink-0 items-center rounded px-4 text-sm font-medium', 'bg-primary text-white' => $tab === $key, 'text-slate-700 hover:bg-slate-50' => $tab !== $key])
               @if ($tab === $key) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>

    @if ($transfers->isEmpty())
        <div class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center text-sm text-slate-600">Aucun transfert ici.</div>
    @else
        <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
            @foreach ($transfers as $transfer)
                <li>
                    <a href="{{ route('transferts.show', $transfer) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium text-slate-900">
                                {{ $transfer->number }} <span class="font-normal text-slate-500">· {{ $transfer->items_count }} ligne{{ $transfer->items_count > 1 ? 's' : '' }}</span>
                            </p>
                            <p class="mt-0.5 truncate text-xs text-slate-500">{{ $transfer->fromShop->displayName() }} → {{ $transfer->toShop->displayName() }} · {{ $transfer->sent_at->format('d/m/Y H:i') }}</p>
                        </div>
                        <x-transfers.status :transfer="$transfer" />
                        <x-icon name="chevron-right" class="size-4 text-slate-400" />
                    </a>
                </li>
            @endforeach
        </ul>
        <div class="mt-4">{{ $transfers->links() }}</div>
    @endif
</x-layouts.app>
