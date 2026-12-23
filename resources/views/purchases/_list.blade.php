{{-- Factures fournisseurs, une par ligne. $showMoney : total, reste, date limite et état ; $withSupplier : nom du fournisseur. --}}
<ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
    @foreach ($purchases as $purchase)
        <li>
            <a href="{{ route('arrivages.show', $purchase) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
                <div class="min-w-0 flex-1">
                    <p class="truncate text-sm font-medium text-slate-900">{{ $purchase->displayNumber() }}@if ($withSupplier) <span class="font-normal text-slate-500">· {{ $purchase->supplier }}</span>@endif</p>
                    <p class="mt-0.5 text-xs text-slate-500 tabular">
                        {{ $purchase->purchased_on->format('d/m/Y') }}@if ($showShop) · {{ $purchase->shop->displayName() }}@endif
                        @if ($showMoney)<span class="block">total {{ fcfa($purchase->total) }}</span>@endif
                    </p>
                </div>
                @if ($showMoney)
                    @php $state = $purchase->state(); @endphp
                    <div class="shrink-0 text-right">
                        <x-purchases.state :state="$state" />
                        @if ($state !== \App\Enums\PurchaseState::Paye)
                            <p class="mt-1 text-sm font-medium text-slate-900 tabular"><span class="sr-only">Reste </span>{{ fcfa($purchase->remaining()) }}</p>
                            @if ($purchase->due_on)<p class="text-xs text-slate-500 tabular">avant le {{ $purchase->due_on->format('d/m/Y') }}</p>@endif
                        @endif
                    </div>
                @endif
                <x-icon name="chevron-right" class="size-4 text-slate-400" />
            </a>
        </li>
    @endforeach
</ul>
