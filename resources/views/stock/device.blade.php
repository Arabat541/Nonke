<x-layouts.app :title="$device->phoneModel->label()">
    <x-page-header :title="$device->phoneModel->label()" :back="route('stock.devices')"
                   :subtitle="$device->condition->label().($device->storage ? ' · '.$device->storage : '').($device->color ? ' · '.$device->color : '')">
        @if ($canCorrect)
            <x-slot:actions>
                <a href="{{ route('appareils.edit', $device) }}" class="btn-secondary">Corriger</a>
            </x-slot:actions>
        @endif
    </x-page-header>

    <dl class="grid grid-cols-2 gap-x-4 gap-y-3 rounded-field border border-slate-200 bg-white p-4 text-sm sm:grid-cols-3">
        <div class="col-span-2 sm:col-span-3"><dt class="text-slate-500">IMEI</dt><dd class="text-base font-semibold tracking-wide text-slate-900 tabular">{{ $device->imei }}</dd></div>
        <div><dt class="text-slate-500">Statut</dt><dd class="font-medium text-slate-900">{{ $device->status->label() }}@if ($reservedBy) · <a href="{{ route('ventes.show', $reservedBy) }}" class="text-primary underline">{{ $reservedBy->displayNumber() }}</a>@endif</dd></div>
        <div><dt class="text-slate-500">Origine</dt><dd class="font-medium text-slate-900">{{ $device->origin->label() }}@if ($tradeSale) · <a href="{{ route('ventes.show', $tradeSale) }}" class="text-primary underline">{{ $tradeSale->displayNumber() }}</a>@endif</dd></div>
        <div><dt class="text-slate-500">Boutique</dt><dd class="font-medium text-slate-900">{{ $device->shop->displayName() }}</dd></div>
        <div><dt class="text-slate-500">Prix de vente</dt>
            <dd @class(['font-semibold tabular', 'text-slate-900' => $device->sale_price !== null, 'text-amber-800' => $device->sale_price === null])>
                {{ $device->sale_price !== null ? fcfa($device->sale_price) : 'Sans prix : ne peut pas être vendu' }}
            </dd>
        </div>
        @if ($purchase)
            @if ($showSupplier)<div><dt class="text-slate-500">Fournisseur</dt><dd class="font-medium"><a href="{{ route('fournisseurs.show', $purchase->supplier_id) }}" class="link">{{ $purchase->supplierRecord->name }}</a></dd></div>@endif
            <div><dt class="text-slate-500">Fin de garantie fournisseur</dt><dd class="font-medium text-slate-900 tabular">{{ $purchase->warrantyEndsOn()?->format('d/m/Y') ?? 'Sans garantie' }}@if ($purchase->warrantyEndsOn() && $purchase->warrantyWarning()) <span class="font-normal text-slate-500">(terminée)</span>@endif</dd></div>
        @endif
        @if ($showCosts)
            <div><dt class="text-slate-500">Prix de revient</dt><dd class="font-medium text-slate-900 tabular">{{ fcfa($device->costPrice()) }}@if ($device->repair_cost > 0) <span class="font-normal text-slate-500">(réparation {{ fcfa($device->repair_cost) }})</span>@endif</dd></div>
            @if ($device->sale_price !== null)
                <div><dt class="text-slate-500">Marge</dt><dd class="font-medium tabular {{ $device->sale_price < $device->costPrice() ? 'text-red-700' : 'text-slate-900' }}">{{ fcfa($device->sale_price - $device->costPrice()) }}</dd></div>
            @endif
        @endif
    </dl>

    @if ($openAfterSale)
        <a href="{{ route('sav.show', $openAfterSale) }}" class="mt-4 flex items-center gap-3 rounded-field border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 hover:bg-amber-100">
            <x-icon name="wrench" class="size-4" /><span class="flex-1">SAV {{ $openAfterSale->number }} en cours · {{ $openAfterSale->status->label() }}</span><x-icon name="chevron-right" class="size-4" />
        </a>
    @elseif ($canOpenAfterSale)
        <a href="{{ route('sav.create', ['imei' => $device->imei]) }}" class="btn-secondary mt-4 w-full sm:w-auto"><x-icon name="wrench" class="size-4" /> Ouvrir un SAV</a>
    @endif

    @if ($canReturn)
        <a href="{{ route('retours-fournisseur.create', ['imei' => $device->imei, ...(auth()->user()->isPatron() ? ['boutique' => $device->shop_id] : [])]) }}" class="btn-secondary mt-4 w-full sm:w-auto"><x-icon name="truck" class="size-4" /> Renvoyer au fournisseur</a>
    @endif

    @if ($repairPlaces)
        <form method="POST" action="{{ route('appareils.reparation', $device) }}" class="mt-4 space-y-4 rounded-field border border-slate-200 bg-white p-4"
              x-data="{ envoi: false }" @submit="envoi = true">
            @csrf
            <input type="hidden" name="idempotency_key" value="{{ old('idempotency_key', (string) \Illuminate\Support\Str::uuid()) }}">
            <div>
                <h2 class="text-base font-semibold text-slate-900">Réparation terminée</h2>
                <p class="mt-0.5 text-sm text-slate-600">L'appareil devient « prêt à vendre ». Le coût sort de la caisse et s'ajoute au prix de revient ; 0 s'il n'y a pas eu de frais.</p>
            </div>
            @foreach (['device', 'amount', 'idempotency_key'] as $key)
                @error($key)<p role="alert" class="field-error">{{ $message }}</p>@enderror
            @endforeach
            <x-number-field name="cost" label="Coût de la réparation" unit="FCFA" required />
            <div>
                <label for="f-place" class="field-label">Payé depuis</label>
                <select id="f-place" name="place" class="field-input">
                    @foreach ($repairPlaces as $place)
                        <option value="{{ $place->value }}" @selected(old('place', 'tiroir') === $place->value)>{{ $place->label() }}</option>
                    @endforeach
                </select>
                @error('place')<p class="field-error">{{ $message }}</p>@enderror
            </div>
            @include('cash._entry')
            <x-field name="note" label="Note" maxlength="255" autocomplete="off" placeholder="Ex. écran changé" />
            <button class="btn-primary w-full sm:w-auto" :disabled="envoi">Terminer la réparation</button>
        </form>
    @endif

    @if ($canPrice)
        <form method="POST" action="{{ route('appareils.prix', $device) }}" class="mt-4 rounded-field border border-slate-200 bg-white p-4"
              x-data="{ envoi: false }" @submit="envoi = true">
            @csrf @method('PATCH')
            <x-number-field name="sale_price" :label="$device->sale_price === null ? 'Fixer le prix de vente' : 'Changer le prix de vente'"
                            :value="$device->sale_price" unit="FCFA" />
            @include('stock._confirm_below_cost')
            <button class="{{ $repairPlaces ? 'btn-secondary' : 'btn-primary' }} mt-3 w-full sm:w-auto" :disabled="envoi">Enregistrer le prix</button>
        </form>
    @elseif ($device->isNew() && $device->sale_price === null)
        <p class="mt-4 rounded-field bg-slate-50 px-4 py-3 text-sm text-slate-600">Appareil neuf : seul le patron enregistre son prix de vente.</p>
    @endif

    @if ($canMarkFound)
        <form method="POST" action="{{ route('appareils.retrouve', $device) }}" class="mt-4 rounded-field border border-slate-200 bg-white p-4"
              x-data="{ envoi: false }" @submit="envoi = true">
            @csrf @method('PATCH')
            <p class="mb-3 text-sm text-slate-600">Cet appareil est déclaré perdu. S'il a été retrouvé, il repasse en stock.</p>
            <x-field name="reason" label="Motif" placeholder="Ex. retrouvé en réserve" required />
            <button class="btn-primary mt-3 w-full sm:w-auto" :disabled="envoi">Appareil retrouvé</button>
        </form>
    @endif

    @include('stock._history')
</x-layouts.app>
