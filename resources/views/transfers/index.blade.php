<x-layouts.app title="Transferts">
    <x-page-header title="Transferts" subtitle="Appareils et accessoires envoyés d'une boutique à l'autre.">
        <x-slot:actions>
            <a href="{{ route('transferts.create') }}" class="btn-primary" aria-label="Nouveau transfert"><x-icon name="plus" /><span class="sm:hidden">Transfert</span><span class="hidden sm:inline">Nouveau transfert</span></a>
        </x-slot:actions>
    </x-page-header>

    <x-tabs :tabs="$tabs" :current="$tab" route="transferts.index" />

    @if ($transfers->isEmpty())
        <div class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center text-sm text-slate-600">Aucun transfert ici.</div>
    @else
        <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
            @foreach ($transfers as $transfer)
                <li>
                    <a href="{{ route('transferts.show', $transfer) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-medium text-slate-900">
                                {{ $transfer->number }} <span class="font-normal text-slate-500">· {{ $transfer->items_count }} ligne{{ $transfer->items_count > 1 ? 's' : '' }}</span>
                            </p>
                            <p class="mt-0.5 text-xs text-slate-500">{{ $transfer->fromShop->displayName() }} → {{ $transfer->toShop->displayName() }} · {{ $transfer->sent_at->format('d/m/Y H:i') }}</p>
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
