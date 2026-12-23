<x-layouts.app title="Accueil">
    <div class="flex items-start justify-between gap-3">
        <div class="min-w-0">
            <h1 class="text-xl font-semibold text-slate-900">Accueil</h1>
            <p class="mt-1 text-sm text-slate-600">{{ $user->name }} · {{ config('nonke_permissions.roles.'.$user->roleName()) }}</p>
        </div>
        @if ($user->can('rapports.voir') && $user->can('marges.voir'))
            <a href="{{ route('rapports.show', 'evolution') }}" class="btn-secondary h-11 shrink-0 px-4 text-sm"><x-icon name="chart" /> Évolution</a>
        @endif
    </div>

    @if ($sales)
        <section class="mt-5 grid grid-cols-2 gap-3 sm:grid-cols-3" aria-label="Ventes">
            <a href="{{ route('ventes.index', ['onglet' => 'jour']) }}" class="col-span-2 rounded-field border border-slate-200 bg-white px-4 py-3 hover:bg-slate-50 sm:col-span-1">
                <p class="flex flex-wrap items-baseline gap-x-2"><span class="text-sm text-slate-600">Ventes du jour</span> <span class="text-2xl font-semibold text-slate-900 tabular">{{ $sales['todayCount'] }}</span></p>
                <p class="text-sm text-slate-600 tabular">{{ fcfa($sales['todayTotal']) }}</p>
            </a>
            @foreach ([
                ['count' => $sales['toValidate'], 'label' => 'Ventes à valider', 'tone' => 'amber'],
                ['count' => $sales['toCollect'], 'label' => 'Ventes à encaisser', 'tone' => 'blue'],
                ['count' => $sales['refused'], 'label' => 'Remises ou reprises refusées', 'tone' => 'red'],
            ] as $card)
                @if ($card['count'] > 0)
                    <a href="{{ route('ventes.index', ['onglet' => 'attente']) }}" @class([
                        'rounded-field border px-4 py-3',
                        'border-blue-200 bg-blue-50 text-blue-900 hover:bg-blue-100' => $card['tone'] === 'blue',
                        'border-red-200 bg-red-50 text-red-900 hover:bg-red-100' => $card['tone'] === 'red',
                        'border-amber-200 bg-amber-50 text-amber-900 hover:bg-amber-100' => $card['tone'] === 'amber',
                    ])>
                        <p class="flex flex-wrap items-baseline gap-x-2"><span class="text-sm">{{ $card['label'] }}</span> <span class="text-2xl font-semibold tabular">{{ $card['count'] }}</span></p>
                    </a>
                @endif
            @endforeach
            @if ($sales['afterSalesToDecide'] > 0)
                <a href="{{ route('sav.index', ['statut' => 'ouvert']) }}" class="rounded-field border border-amber-200 bg-amber-50 px-4 py-3 text-amber-900 hover:bg-amber-100">
                    <p class="flex flex-wrap items-baseline gap-x-2"><span class="text-sm">SAV à décider</span> <span class="text-2xl font-semibold tabular">{{ $sales['afterSalesToDecide'] }}</span></p>
                </a>
            @endif
        </section>
    @endif

    @if ($credits && array_sum($credits) > 0)
        <section class="mt-5 grid grid-cols-2 gap-3 sm:grid-cols-3" aria-label="Crédits">
            @foreach ([
                ['count' => $credits['inDefault'], 'label' => 'Clients en défaut', 'tab' => 'retard', 'tone' => 'red'],
                ['count' => $credits['late'], 'label' => 'Crédits en retard', 'tab' => 'retard', 'tone' => 'red'],
                ['count' => $credits['toApprove'], 'label' => 'Crédits à accorder', 'tab' => 'signer', 'tone' => 'amber'],
                ['count' => $credits['toReview'], 'label' => 'Remises sur crédit à valider', 'tab' => 'signer', 'tone' => 'amber'],
                ['count' => $credits['refused'], 'label' => 'Crédits refusés', 'tab' => 'signer', 'tone' => 'red'],
                ['count' => $credits['toSign'], 'label' => 'Contrats à signer', 'tab' => 'signer', 'tone' => 'blue'],
            ] as $card)
                @if ($card['count'] > 0)
                    <a href="{{ route('credits.index', ['onglet' => $card['tab']]) }}" @class([
                        'rounded-field border px-4 py-3',
                        'border-blue-200 bg-blue-50 text-blue-900 hover:bg-blue-100' => $card['tone'] === 'blue',
                        'border-red-200 bg-red-50 text-red-900 hover:bg-red-100' => $card['tone'] === 'red',
                        'border-amber-200 bg-amber-50 text-amber-900 hover:bg-amber-100' => $card['tone'] === 'amber',
                    ])>
                        <p class="flex flex-wrap items-baseline gap-x-2"><span class="text-sm">{{ $card['label'] }}</span> <span class="text-2xl font-semibold tabular">{{ $card['count'] }}</span></p>
                    </a>
                @endif
            @endforeach
        </section>
    @endif

    @if ($cash['toVerify'] > 0 || $cash['toClose'] > 0 || $cash['expenses'] > 0)
        <section class="mt-5 grid grid-cols-2 gap-3 sm:grid-cols-3" aria-label="Caisse">
            @foreach ([
                ['count' => $cash['toVerify'], 'label' => 'Caisse à vérifier', 'tone' => 'amber'],
                ['count' => $cash['toClose'], 'label' => 'Caisse vérifiée à clôturer', 'tone' => 'blue'],
                ['count' => $cash['expenses'], 'label' => 'Dépenses à approuver', 'tone' => 'amber'],
            ] as $card)
                @if ($card['count'] > 0)
                    <a href="{{ route('caisse.index') }}" @class([
                        'rounded-field border px-4 py-3',
                        'border-blue-200 bg-blue-50 text-blue-900 hover:bg-blue-100' => $card['tone'] === 'blue',
                        'border-amber-200 bg-amber-50 text-amber-900 hover:bg-amber-100' => $card['tone'] === 'amber',
                    ])>
                        <p class="flex flex-wrap items-baseline gap-x-2"><span class="text-sm">{{ $card['label'] }}</span> <span class="text-2xl font-semibold tabular">{{ $card['count'] }}</span></p>
                    </a>
                @endif
            @endforeach
        </section>
    @endif

    @if ($suppliers['due'] > 0 || $suppliers['returnsAlert'] > 0)
        <section class="mt-5 grid grid-cols-2 gap-3 sm:grid-cols-3" aria-label="Fournisseurs">
            @if ($shops->isNotEmpty() && $suppliers['due'] > 0)
                <a href="{{ route('fournisseurs.index', ['tri' => 'solde']) }}" class="rounded-field border border-slate-200 bg-white px-4 py-3 hover:bg-slate-50">
                    <p class="text-sm text-slate-600">À payer aux fournisseurs</p>
                    <p class="text-lg font-semibold text-slate-900 tabular">{{ fcfa($suppliers['due']) }}</p>
                </a>
            @endif
            @if ($suppliers['soon'] > 0)
                <a href="{{ route('fournisseurs.index', ['tri' => 'solde']) }}" class="rounded-field border border-amber-200 bg-amber-50 px-4 py-3 text-amber-900 hover:bg-amber-100">
                    <p class="text-sm">À payer dans les 7 jours</p>
                    <p class="text-lg font-semibold tabular">{{ fcfa($suppliers['soon']) }}</p>
                </a>
            @endif
            @if ($suppliers['lateCount'] > 0)
                <a href="{{ route('arrivages.index', ['etat' => 'en_retard']) }}" class="rounded-field border border-red-200 bg-red-50 px-4 py-3 text-red-900 hover:bg-red-100">
                    <p class="flex flex-wrap items-baseline gap-x-2"><span class="text-sm">Fournisseurs en retard</span> <span class="text-2xl font-semibold tabular">{{ $suppliers['lateCount'] }}</span></p>
                    <p class="text-sm tabular">{{ fcfa($suppliers['late']) }}</p>
                </a>
            @endif
            @if ($suppliers['returnsAlert'] > 0)
                <a href="{{ route('retours-fournisseur.index') }}" class="rounded-field border border-red-200 bg-red-50 px-4 py-3 text-red-900 hover:bg-red-100">
                    <p class="flex flex-wrap items-baseline gap-x-2"><span class="text-sm">Retours fournisseur en alerte</span> <span class="text-2xl font-semibold tabular">{{ $suppliers['returnsAlert'] }}</span></p>
                </a>
            @endif
        </section>
    @endif

    <section class="mt-5 grid grid-cols-2 gap-3 sm:grid-cols-3" aria-label="Stock">
        <a href="{{ route('stock.devices') }}" class="rounded-field border border-slate-200 bg-white px-4 py-3 hover:bg-slate-50">
            <p class="text-2xl font-semibold text-slate-900 tabular">{{ $stock['devices'] }}</p>
            <p class="text-sm text-slate-600">{{ $stock['devices'] > 1 ? 'appareils en stock' : 'appareil en stock' }}</p>
        </a>
        @if ($stock['newWithoutPrice'] > 0)
            <a href="{{ route('stock.devices', ['etat' => 'neuf', 'sans_prix' => 1]) }}" class="rounded-field border border-amber-200 bg-amber-50 px-4 py-3 hover:bg-amber-100">
                <p class="text-2xl font-semibold text-amber-900 tabular">{{ $stock['newWithoutPrice'] }}</p>
                <p class="text-sm text-amber-900">{{ $stock['newWithoutPrice'] > 1 ? 'appareils neufs sans prix' : 'appareil neuf sans prix' }}</p>
            </a>
        @endif
        @if ($stock['toRepair'] > 0)
            <a href="{{ route('stock.devices', ['statut' => 'a_reparer']) }}" class="rounded-field border border-blue-200 bg-blue-50 px-4 py-3 text-blue-900 hover:bg-blue-100">
                <p class="text-2xl font-semibold tabular">{{ $stock['toRepair'] }}</p>
                <p class="text-sm">{{ $stock['toRepair'] > 1 ? 'appareils à réparer' : 'appareil à réparer' }}</p>
            </a>
        @endif
        @if ($stock['below'] > 0)
            <a href="{{ route('stock.accessories', ['sous_seuil' => 1]) }}" class="rounded-field border border-amber-200 bg-amber-50 px-4 py-3 hover:bg-amber-100">
                <p class="text-2xl font-semibold text-amber-900 tabular">{{ $stock['below'] }}</p>
                <p class="text-sm text-amber-900">{{ $stock['below'] > 1 ? 'accessoires sous le seuil' : 'accessoire sous le seuil' }}</p>
            </a>
        @endif
        @if ($transfers)
            @foreach ([
                ['count' => $transfers['toReceive'], 'one' => 'transfert à recevoir', 'many' => 'transferts à recevoir', 'tab' => 'recevoir', 'tone' => 'blue'],
                ['count' => $transfers['alert'], 'one' => 'transfert en alerte', 'many' => 'transferts en alerte', 'tab' => 'historique', 'tone' => 'red'],
                ['count' => $transfers['toSettle'], 'one' => 'transfert à régler', 'many' => 'transferts à régler', 'tab' => 'regler', 'tone' => 'amber'],
            ] as $card)
                @if ($card['count'] > 0)
                    <a href="{{ route('transferts.index', ['onglet' => $card['tab']]) }}" @class([
                        'rounded-field border px-4 py-3',
                        'border-blue-200 bg-blue-50 text-blue-900 hover:bg-blue-100' => $card['tone'] === 'blue',
                        'border-red-200 bg-red-50 text-red-900 hover:bg-red-100' => $card['tone'] === 'red',
                        'border-amber-200 bg-amber-50 text-amber-900 hover:bg-amber-100' => $card['tone'] === 'amber',
                    ])>
                        <p class="text-2xl font-semibold tabular">{{ $card['count'] }}</p>
                        <p class="text-sm">{{ $card['count'] > 1 ? $card['many'] : $card['one'] }}</p>
                    </a>
                @endif
            @endforeach
        @endif
    </section>

    @can('stock.acheter')
        <a href="{{ route('arrivages.create') }}" class="btn-primary mt-3 w-full sm:w-auto"><x-icon name="plus" /> Nouvelle facture fournisseur</a>
    @endcan

    @if ($shop)
        <section class="mt-5 rounded-field border border-slate-200 bg-white">
            <div class="border-b border-slate-200 px-4 py-3">
                <h2 class="text-sm font-semibold text-slate-900">{{ $shop->displayName() }}</h2>
            </div>
            <dl class="divide-y divide-slate-100 text-sm">
                <div class="flex gap-3 px-4 py-3">
                    <dt class="flex w-24 shrink-0 items-center gap-2 text-slate-500"><x-icon name="map-pin" class="size-4" />Adresse</dt>
                    <dd class="text-slate-900">{{ $shop->address ?: 'Non renseignée' }}</dd>
                </div>
                <div class="flex gap-3 px-4 py-3">
                    <dt class="flex w-24 shrink-0 items-center gap-2 text-slate-500"><x-icon name="phone" class="size-4" />Numéros</dt>
                    <dd class="tabular text-slate-900">{{ collect([$shop->phone_1, $shop->phone_2])->filter()->map(fn ($n) => \App\Support\Phone::format($n))->implode(' · ') ?: 'Non renseignés' }}</dd>
                </div>
            </dl>
        </section>
    @elseif ($user->isPatron())
        <section class="mt-5">
            <div class="flex items-end justify-between gap-3">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-slate-500">Boutiques</h2>
                @if (Route::has('boutiques.create'))
                    <a href="{{ route('boutiques.create') }}" class="text-sm font-semibold text-primary hover:underline">Ajouter</a>
                @endif
            </div>

            @if ($shops->isEmpty())
                <div class="mt-3 rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center">
                    <p class="text-sm font-medium text-slate-900">Aucune boutique pour l'instant.</p>
                    <p class="mt-1 text-sm text-slate-600">Commencez par créer la boutique d'Abengourou.</p>
                    @if (Route::has('boutiques.create'))
                        <a href="{{ route('boutiques.create') }}" class="btn-primary mt-4"><x-icon name="plus" />Créer une boutique</a>
                    @endif
                </div>
            @else
                <ul class="mt-3 divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
                    @foreach ($shops as $s)
                        @php $p = $perShop[$s->id]; @endphp
                        <li class="flex items-start justify-between gap-3 px-4 py-3">
                            <div class="min-w-0">
                                <p class="font-medium text-slate-900">{{ $s->displayName() }}</p>
                                <p class="text-sm text-slate-700 tabular">{{ $p['sales'] }} {{ $p['sales'] > 1 ? 'ventes' : 'vente' }} aujourd'hui{{ $p['sales'] > 0 ? ', '.fcfa($p['total']) : '' }}</p>
                                <p class="text-sm text-slate-600 tabular">Tiroir {{ fcfa($p['drawer']) }}, coffre {{ fcfa($p['safe']) }}</p>
                                @php
                                    $alerts = array_filter([
                                        $p['late'] ? $p['late'].($p['late'] > 1 ? ' crédits' : ' crédit').' en retard' : null,
                                        $p['alert'] ? $p['alert'].($p['alert'] > 1 ? ' transferts' : ' transfert').' en alerte' : null,
                                        $p['below'] ? $p['below'].($p['below'] > 1 ? ' accessoires' : ' accessoire').' sous le seuil' : null,
                                    ]);
                                    $calm = $p['transit'] - $p['alert'];
                                @endphp
                                @if ($alerts)<p class="text-sm font-medium text-red-700">{{ ucfirst(implode(', ', $alerts)) }}</p>@endif
                                @if ($calm > 0)<p class="text-sm text-slate-600">{{ $calm }} {{ $calm > 1 ? 'transferts' : 'transfert' }} en transit</p>@endif
                            </div>
                            <form method="POST" action="{{ route('shop-context.update') }}">
                                @csrf
                                <input type="hidden" name="shop_id" value="{{ $s->id }}">
                                <button class="flex h-10 cursor-pointer items-center gap-1 rounded-field px-3 text-sm font-medium text-primary hover:bg-primary-light">
                                    Consulter<x-icon name="chevron-right" class="size-4" />
                                </button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endif
</x-layouts.app>
