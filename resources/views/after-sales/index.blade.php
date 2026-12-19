<x-layouts.app title="SAV">
    <x-page-header title="SAV" subtitle="Retours sous garantie des appareils vendus.">
        <x-slot:actions>
            <a href="{{ route('sav.create') }}" class="btn-primary px-3 sm:px-5" aria-label="Ouvrir un SAV"><x-icon name="plus" /><span class="hidden sm:inline">Ouvrir un SAV</span></a>
        </x-slot:actions>
    </x-page-header>

    <nav class="mb-4 flex gap-1 overflow-x-auto rounded-field border border-slate-200 bg-white p-1" aria-label="Onglets">
        @foreach (['' => 'Tous'] + collect(\App\Enums\AfterSaleStatus::cases())->mapWithKeys(fn ($s) => [$s->value => $s->label()])->all() as $key => $label)
            @php $current = ($status ?? '') === $key; @endphp
            <a href="{{ route('sav.index', $key !== '' ? ['statut' => $key] : []) }}" @class(['flex h-10 shrink-0 items-center rounded px-4 text-sm font-medium', 'bg-primary text-white' => $current, 'text-slate-700 hover:bg-slate-50' => ! $current])
               @if ($current) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>

    @if ($afterSales->isEmpty())
        <div class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center text-sm text-slate-600">Aucun SAV ici.</div>
    @else
        <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
            @foreach ($afterSales as $afterSale)
                <li>
                    <a href="{{ route('sav.show', $afterSale) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium text-slate-900">
                                {{ $afterSale->number }} <span class="font-normal text-slate-500">· {{ $afterSale->device->phoneModel->label() }}</span>
                            </p>
                            <p class="mt-0.5 truncate text-xs text-slate-500">
                                IMEI {{ $afterSale->device->imei }} · {{ $afterSale->sale->customer?->name ?? 'Sans client' }} · {{ $afterSale->opened_at->format('d/m/Y H:i') }}@if ($showShop) · {{ $afterSale->shop->displayName() }}@endif
                            </p>
                        </div>
                        <x-after-sales.status :after-sale="$afterSale" />
                        <x-icon name="chevron-right" class="size-4 text-slate-400" />
                    </a>
                </li>
            @endforeach
        </ul>
        <div class="mt-4">{{ $afterSales->links() }}</div>
    @endif
</x-layouts.app>
