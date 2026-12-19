<x-layouts.app :title="'Arrivage du '.$purchase->purchased_on->format('d/m/Y')">
    @if (session('status'))
        {{-- Arrivage enregistré : le brouillon gardé dans le navigateur n'a plus lieu d'être. --}}
        <script>try { localStorage.removeItem('nonke.arrivage.{{ auth()->id() }}'); } catch (e) {}</script>
    @endif

    <x-page-header :title="'Arrivage du '.$purchase->purchased_on->format('d/m/Y')" :back="route('stock.devices')"
                   :subtitle="$purchase->supplier.($purchase->invoice_number ? ' · facture '.$purchase->invoice_number : '')" />

    <dl class="mb-6 grid grid-cols-2 gap-3 rounded-field border border-slate-200 bg-white p-4 text-sm sm:grid-cols-4">
        <div><dt class="text-slate-500">Boutique</dt><dd class="font-medium text-slate-900">{{ $purchase->shop->displayName() }}</dd></div>
        <div><dt class="text-slate-500">Saisi par</dt><dd class="font-medium text-slate-900">{{ $purchase->user->name }}</dd></div>
        <div><dt class="text-slate-500">Le</dt><dd class="font-medium text-slate-900 tabular">{{ $purchase->created_at->format('d/m/Y H:i') }}</dd></div>
        @if ($showCosts)
            <div><dt class="text-slate-500">Total de l'achat</dt><dd class="font-semibold text-slate-900 tabular">{{ fcfa($total) }}</dd></div>
        @endif
    </dl>

    @if ($devices->isNotEmpty())
        <h2 class="mb-3 text-base font-semibold text-slate-900">Téléphones et tablettes <span class="font-normal text-slate-500">({{ $devices->count() }})</span></h2>
        <ul class="mb-6 divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
            @foreach ($devices as $movement)
                @php $device = $movement->item; @endphp
                <li>
                    <a href="{{ route('appareils.show', $device) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium text-slate-900">{{ $device->phoneModel->label() }} <span class="font-normal text-slate-500">· {{ $device->condition->label() }}</span></p>
                            <p class="mt-0.5 text-xs text-slate-500 tabular">IMEI {{ $device->imei }}@if ($showCosts) · achat {{ fcfa($movement->unit_cost) }}@endif</p>
                        </div>
                        <span class="text-sm tabular text-slate-900">{{ $device->sale_price !== null ? fcfa($device->sale_price) : 'Sans prix' }}</span>
                        <x-icon name="chevron-right" class="size-4 text-slate-400" />
                    </a>
                </li>
            @endforeach
        </ul>
    @endif

    @if ($products->isNotEmpty())
        <h2 class="mb-3 text-base font-semibold text-slate-900">Accessoires</h2>
        <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
            @foreach ($products as $movement)
                <li>
                    <a href="{{ route('accessoires-stock.show', $movement->item) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium text-slate-900">{{ $movement->item->accessory->name }}</p>
                            <p class="mt-0.5 text-xs text-slate-500 tabular">{{ $movement->quantity }} pièce{{ $movement->quantity > 1 ? 's' : '' }}@if ($showCosts) · {{ fcfa($movement->unit_cost) }} l'unité@endif</p>
                        </div>
                        <x-icon name="chevron-right" class="size-4 text-slate-400" />
                    </a>
                </li>
            @endforeach
        </ul>
    @endif

    @can('stock.acheter')
        <a href="{{ route('arrivages.create') }}" class="btn-secondary mt-6 w-full sm:w-auto"><x-icon name="plus" /> Nouvel arrivage</a>
    @endcan
</x-layouts.app>
