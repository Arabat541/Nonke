{{-- Lignes de caisse, montants ligne par ligne (sans total). $mark : repère d'un comptage en cours (facultatif). --}}
@php $mark ??= null; @endphp
<ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white text-sm">
    @foreach ($lines as $line)
        @php
            $source = $line->source;
            $link = match (true) {
                $source instanceof \App\Models\Payment && $source->after_sale_id && auth()->user()->can('ventes.vendre') => [route('sav.show', $source->after_sale_id), 'SAV'],
                $source instanceof \App\Models\AfterSale && auth()->user()->can('ventes.vendre') => [route('sav.show', $source), 'SAV'],
                $source instanceof \App\Models\Payment && $source->sale_id && auth()->user()->can('ventes.vendre') => [route('ventes.show', $source->sale_id), 'Vente'],
                $source instanceof \App\Models\DeviceRepair => [route('appareils.show', $source->device_id), 'Appareil'],
                $source instanceof \App\Models\SupplierPayment && \App\Support\SupplierAccess::seesAmounts(auth()->user()) => [route('paiements-fournisseur.show', $source), 'Paiement'],
                $source instanceof \App\Models\SupplierPayment && \App\Support\SupplierAccess::seesSuppliers(auth()->user()) => [route('fournisseurs.show', $source->supplier_id), 'Fournisseur'],
                $source instanceof \App\Models\Purchase => [route('arrivages.show', $source), 'Facture'],
                $source instanceof \App\Models\CashClosing => [route('caisse.closings.show', $source), 'Clôture'],
                default => null,
            };
        @endphp
        <li class="flex items-start gap-3 px-4 py-3">
            <div class="min-w-0 flex-1">
                <p class="font-medium text-slate-900">
                    {{ $line->type->label() }} · {{ $line->bucket->label() }}
                    @if ($mark !== null && $line->id > $mark)<span class="ml-1 rounded bg-slate-100 px-1.5 py-0.5 text-xs font-normal text-slate-600">après le comptage</span>@endif
                </p>
                <p class="mt-0.5 text-xs text-slate-500">
                    {{ $line->created_at->format('d/m/Y H:i') }}@if ($line->user) · {{ $line->user->name }}@endif
                    @if ($line->reference) · réf. {{ $line->reference }}@endif
                    @if ($link) · <a href="{{ $link[0] }}" class="font-medium text-primary hover:underline">{{ $link[1] }}</a>@endif
                </p>
                @if ($line->reason)<p class="mt-0.5 text-xs text-slate-600">{{ $line->reason }}</p>@endif
            </div>
            <p @class(['tabular font-medium', 'text-slate-900' => $line->amount > 0, 'text-red-700' => $line->amount < 0])>{{ $line->amount > 0 ? '+ ' : '− ' }}{{ fcfa(abs($line->amount)) }}</p>
        </li>
    @endforeach
</ul>
