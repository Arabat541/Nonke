<x-layouts.app title="Stock">
    <x-page-header title="Stock">
        <x-slot:actions>@include('stock._new', ['active' => 'devices'])</x-slot:actions>
    </x-page-header>
    @include('stock._tabs', ['active' => 'devices'])

    @if ($newWithoutPrice > 0 && ! $filters['sans_prix'])
        <a href="{{ route('stock.devices', ['etat' => 'neuf', 'sans_prix' => 1]) }}"
           class="mb-4 flex items-center justify-between gap-3 rounded-field border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 hover:bg-amber-100">
            <span><strong class="tabular">{{ $newWithoutPrice }}</strong> {{ $newWithoutPrice > 1 ? 'appareils neufs sans prix' : 'appareil neuf sans prix' }} : ils ne peuvent pas être vendus.</span>
            <span class="shrink-0 font-semibold">Fixer les prix</span>
        </a>
    @endif

    @php $advanced = $filters['statut'] || $filters['etat'] || $filters['modele']; @endphp
    <form method="GET" action="{{ route('stock.devices') }}" class="mb-4 rounded-field border border-slate-200 bg-white p-3"
          x-data="{ open: {{ $advanced ? 'true' : 'false' }} }">
        <div class="flex gap-2">
            <label for="f-imei" class="sr-only">Rechercher un IMEI</label>
            <input id="f-imei" name="imei" value="{{ $filters['imei'] }}" inputmode="numeric" class="field-input tabular min-w-0 flex-1" placeholder="IMEI (quelques chiffres)" autocomplete="off">
            <button class="btn-secondary shrink-0">Chercher</button>
        </div>
        <button type="button" class="mt-2 flex h-11 items-center gap-1 text-sm font-medium text-primary sm:hidden" @click="open = ! open" :aria-expanded="open">
            <span x-text="open ? 'Masquer les filtres' : 'Plus de filtres'">Plus de filtres</span>
        </button>
        <div class="mt-2 grid gap-2 sm:mt-3 sm:!grid sm:grid-cols-3" :class="open ? 'grid' : 'hidden'" @if (! $advanced) x-cloak @endif>
            <div>
                <label for="f-statut" class="sr-only">Statut</label>
                <select id="f-statut" name="statut" class="field-input" onchange="this.form.submit()">
                    <option value="">Tous en stock</option>
                    @foreach (\App\Enums\DeviceStatus::cases() as $case)
                        <option value="{{ $case->value }}" @selected($filters['statut'] === $case->value)>{{ $case->label() }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="f-etat" class="sr-only">État</label>
                <select id="f-etat" name="etat" class="field-input" onchange="this.form.submit()">
                    <option value="">Neufs et occasions</option>
                    @foreach (\App\Enums\DeviceCondition::cases() as $case)
                        <option value="{{ $case->value }}" @selected($filters['etat'] === $case->value)>{{ $case->label() }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="f-modele" class="sr-only">Modèle</label>
                <select id="f-modele" name="modele" class="field-input" onchange="this.form.submit()">
                    <option value="">Tous les modèles</option>
                    @foreach ($models as $m)
                        <option value="{{ $m->id }}" @selected($filters['modele'] === $m->id)>{{ $m->label() }}</option>
                    @endforeach
                </select>
            </div>
        </div>
        @if ($filters['sans_prix'])<input type="hidden" name="sans_prix" value="1">@endif
        @if (array_filter($filters))
            <a href="{{ route('stock.devices') }}" class="mt-2 inline-flex h-11 items-center text-sm font-medium text-slate-600 hover:underline">Effacer les filtres</a>
        @endif
    </form>

    @if ($filters['sans_prix'])
        <p class="mb-3 text-sm text-slate-600">Appareils sans prix de vente. <a href="{{ route('stock.devices') }}" class="font-medium link">Voir tout le stock</a></p>
    @endif

    @if ($devices->isEmpty())
        <div class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center">
            <p class="text-sm font-medium text-slate-900">Aucun appareil.</p>
            <p class="mt-1 text-sm text-slate-600">{{ array_filter($filters) ? 'Aucun appareil ne correspond à ces filtres.' : 'Les appareils entrent en stock par une facture fournisseur.' }}</p>
        </div>
    @else
        <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
            @foreach ($devices as $d)
                <li>
                    <a href="{{ route('appareils.show', $d) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-medium text-slate-900">
                                {{ $d->phoneModel->label() }}
                                <span class="font-normal text-slate-500">· {{ $d->condition->label() }}@if ($d->storage) · {{ $d->storage }}@endif</span>
                            </p>
                            <p class="mt-0.5 text-xs text-slate-500">
                                <span class="tabular">{{ $d->imei }}</span> · {{ $d->status->label() }}
                                @if ($showShop) · {{ $d->shop->displayName() }}@endif
                                @if ($showCosts) · revient <span class="tabular">{{ fcfa($d->costPrice()) }}</span>@endif
                            </p>
                        </div>
                        <span @class(['shrink-0 text-sm tabular', 'font-semibold text-slate-900' => $d->sale_price !== null, 'text-amber-800' => $d->sale_price === null])>
                            {{ $d->sale_price !== null ? fcfa($d->sale_price) : 'Sans prix' }}
                        </span>
                        <x-icon name="chevron-right" class="size-4 text-slate-400" />
                    </a>
                </li>
            @endforeach
        </ul>
        <div class="mt-4">{{ $devices->links() }}</div>
    @endif
</x-layouts.app>
