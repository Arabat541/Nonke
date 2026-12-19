<x-layouts.app :title="$product->accessory->name">
    <x-page-header :title="$product->accessory->name" :back="route('stock.accessories')"
                   :subtitle="($product->accessory->category ? $product->accessory->category.' · ' : '').$product->shop->displayName()" />

    <dl class="grid grid-cols-2 gap-x-4 gap-y-3 rounded-field border border-slate-200 bg-white p-4 text-sm sm:grid-cols-4">
        <div><dt class="text-slate-500">Quantité</dt>
            <dd class="text-base font-semibold text-slate-900 tabular">{{ $product->quantity }} en stock</dd>
            @if ($product->isBelowThreshold())<dd class="text-xs font-semibold text-amber-800">Sous le seuil</dd>@endif
        </div>
        <div><dt class="text-slate-500">Seuil d'alerte</dt><dd class="font-medium text-slate-900 tabular">{{ $product->alert_threshold ?: 'Aucun' }}</dd></div>
        <div><dt class="text-slate-500">Prix de vente</dt>
            <dd @class(['font-semibold tabular', 'text-slate-900' => $product->sale_price !== null, 'text-amber-800' => $product->sale_price === null])>{{ $product->sale_price !== null ? fcfa($product->sale_price) : 'Sans prix' }}</dd>
        </div>
        @if ($showCosts)
            <div><dt class="text-slate-500">Coût moyen</dt><dd class="font-medium text-slate-900 tabular">{{ fcfa($product->average_cost) }}</dd></div>
        @endif
    </dl>

    @if ($canPrice)
        <form method="POST" action="{{ route('accessoires-stock.update', $product) }}" class="mt-4 rounded-field border border-slate-200 bg-white p-4"
              x-data="{ envoi: false }" @submit="envoi = true">
            @csrf @method('PATCH')
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <x-number-field name="sale_price" label="Prix de vente" :value="$product->sale_price" unit="FCFA" :required="false" />
                    @include('stock._confirm_below_cost')
                </div>
                <x-number-field name="alert_threshold" label="Seuil d'alerte" :value="$product->alert_threshold"
                                hint="Alerte quand la quantité descend à ce nombre. 0 : pas d'alerte." />
            </div>
            <button class="btn-primary mt-3 w-full sm:w-auto" :disabled="envoi">Enregistrer</button>
        </form>
    @endif

    @include('stock._history')
</x-layouts.app>
