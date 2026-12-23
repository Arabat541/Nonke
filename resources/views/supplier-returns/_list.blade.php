{{-- Retours, un par ligne (scope withPending). $withSupplier : nom du fournisseur ; $showShop : boutique qui renvoie. --}}
<ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
    @foreach ($returns as $return)
        <li>
            <a href="{{ route('retours-fournisseur.show', $return) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
                <div class="min-w-0 flex-1">
                    <p class="truncate text-sm font-medium text-slate-900">{{ $return->number }}@if ($withSupplier) <span class="font-normal text-slate-500">· {{ $return->supplier->name }}</span>@endif</p>
                    <p class="mt-0.5 text-xs text-slate-500 tabular">
                        {{ $return->sent_at->format('d/m/Y') }}@if ($showShop) · {{ $return->shop->displayName() }}@endif · {{ $return->lines_count }} ligne{{ $return->lines_count > 1 ? 's' : '' }}@if ($return->status === \App\Enums\SupplierReturnStatus::Envoye) · {{ $return->pending_count }} en attente @endif
                    </p>
                </div>
                <x-supplier-returns.status :return="$return" />
                <x-icon name="chevron-right" class="size-4 text-slate-400" />
            </a>
        </li>
    @endforeach
</ul>
