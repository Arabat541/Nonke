<x-layouts.app title="Accueil">
    @php
        // [urgence, nombre, libellé au singulier, au pluriel, adresse, montant] ; seules les lignes non nulles s'affichent, le rouge d'abord.
        $late = fcfa($suppliers['late']);
        $tasks = collect([
            ['danger', (int) $backupLate, 'Sauvegarde en retard', 'Sauvegardes en retard', route('reglages.edit').'#sauvegarde'],
            ['danger', $credits['inDefault'] ?? 0, 'Client en défaut', 'Clients en défaut', route('credits.index', ['onglet' => 'retard'])],
            ['danger', $credits['late'] ?? 0, 'Crédit en retard', 'Crédits en retard', route('credits.index', ['onglet' => 'retard'])],
            ['danger', $transfers['alert'] ?? 0, 'Transfert en alerte', 'Transferts en alerte', route('transferts.index', ['onglet' => 'historique'])],
            ['danger', $suppliers['lateCount'], 'Fournisseur en retard', 'Fournisseurs en retard', route('arrivages.index', ['etat' => 'en_retard']), $late],
            ['danger', $suppliers['returnsAlert'], 'Retour fournisseur en alerte', 'Retours fournisseur en alerte', route('retours-fournisseur.index')],
            ['danger', $sales['refused'] ?? 0, 'Remise ou reprise refusée', 'Remises ou reprises refusées', route('ventes.index', ['onglet' => 'attente'])],
            ['danger', $credits['refused'] ?? 0, 'Crédit refusé', 'Crédits refusés', route('credits.index', ['onglet' => 'signer'])],
            ['warning', $sales['toValidate'] ?? 0, 'Vente à valider', 'Ventes à valider', route('ventes.index', ['onglet' => 'attente'])],
            ['warning', $credits['toApprove'] ?? 0, 'Crédit à accorder', 'Crédits à accorder', route('credits.index', ['onglet' => 'signer'])],
            ['warning', $credits['toReview'] ?? 0, 'Remise sur crédit à valider', 'Remises sur crédit à valider', route('credits.index', ['onglet' => 'signer'])],
            ['warning', $sales['afterSalesToDecide'] ?? 0, 'SAV à décider', 'SAV à décider', route('sav.index', ['statut' => 'ouvert'])],
            ['warning', $cash['toVerify'], 'Caisse à vérifier', 'Caisses à vérifier', route('caisse.index')],
            ['warning', $cash['expenses'], 'Dépense à approuver', 'Dépenses à approuver', route('caisse.index')],
            ['warning', $transfers['toSettle'] ?? 0, 'Transfert à régler', 'Transferts à régler', route('transferts.index', ['onglet' => 'regler'])],
            ['warning', $suppliers['soonCount'], 'Fournisseur à payer dans les 7 jours', 'Fournisseurs à payer dans les 7 jours', route('fournisseurs.index', ['tri' => 'solde']), fcfa($suppliers['soon'])],
            ['warning', $stock['newWithoutPrice'], 'Appareil neuf sans prix', 'Appareils neufs sans prix', route('stock.devices', ['etat' => 'neuf', 'sans_prix' => 1])],
            ['warning', $stock['below'], 'Accessoire sous le seuil', 'Accessoires sous le seuil', route('stock.accessories', ['sous_seuil' => 1])],
            ['info', $sales['toCollect'] ?? 0, 'Vente à encaisser', 'Ventes à encaisser', route('ventes.index', ['onglet' => 'attente'])],
            ['info', $credits['toSign'] ?? 0, 'Contrat à signer', 'Contrats à signer', route('credits.index', ['onglet' => 'signer'])],
            ['info', $cash['toClose'], 'Caisse vérifiée à clôturer', 'Caisses vérifiées à clôturer', route('caisse.index')],
            ['info', $transfers['toReceive'] ?? 0, 'Transfert à recevoir', 'Transferts à recevoir', route('transferts.index', ['onglet' => 'recevoir'])],
            ['info', $stock['toRepair'], 'Appareil à réparer', 'Appareils à réparer', route('stock.devices', ['statut' => 'a_reparer'])],
        ])->filter(fn ($task) => $task[1] > 0);
    @endphp

    <x-page-header title="Accueil" :subtitle="$user->name.' · '.config('nonke_permissions.roles.'.$user->roleName())">
        @if ($user->can('rapports.voir') && $user->can('marges.voir'))
            <x-slot:actions>
                <a href="{{ route('rapports.show', 'evolution') }}" class="btn-secondary h-11 px-4 text-sm"><x-icon name="chart" /> Évolution</a>
            </x-slot:actions>
        @endif
    </x-page-header>

    <section class="rounded-field border border-slate-200 bg-white" aria-label="Chiffres du jour">
        @if ($sales)
            <a href="{{ route('ventes.index', ['onglet' => 'jour']) }}" class="flex items-center gap-3 px-4 py-4 hover:bg-slate-50 active:bg-slate-100">
                <span class="min-w-0 flex-1">
                    <span class="block text-sm text-slate-600">Ventes du jour</span>
                    <span class="mt-0.5 block text-2xl font-semibold text-slate-900 tabular">{{ fcfa($sales['todayTotal']) }}</span>
                    <span class="block text-sm text-slate-600 tabular">{{ $sales['todayCount'] ?: 'Aucune' }} {{ $sales['todayCount'] > 1 ? 'ventes' : 'vente' }}</span>
                </span>
                <x-icon name="chevron-right" class="size-4 text-slate-400" />
            </a>
        @endif
        <div @class(['grid divide-x divide-slate-100', 'border-t border-slate-100' => $sales, 'grid-cols-2' => $shops->isNotEmpty() && $suppliers['due'] > 0])>
            <a href="{{ route('stock.devices') }}" class="px-4 py-3 hover:bg-slate-50 active:bg-slate-100">
                <span class="block text-sm text-slate-600">Appareils en stock</span>
                <span class="block text-base font-semibold text-slate-900 tabular">{{ $stock['devices'] }}</span>
            </a>
            @if ($shops->isNotEmpty() && $suppliers['due'] > 0)
                <a href="{{ route('fournisseurs.index', ['tri' => 'solde']) }}" class="px-4 py-3 hover:bg-slate-50 active:bg-slate-100">
                    <span class="block text-sm text-slate-600">Dû aux fournisseurs</span>
                    <span class="block text-base font-semibold text-slate-900 tabular">{{ fcfa($suppliers['due']) }}</span>
                </a>
            @endif
        </div>
    </section>

    @if ($sales || $user->can('stock.acheter'))
        <div class="mt-4 flex flex-col gap-3 sm:flex-row">
            @if ($sales)<a href="{{ route('ventes.create') }}" class="btn-primary"><x-icon name="cart" /> Nouvelle vente</a>@endif
            @can('stock.acheter')
                <a href="{{ route('arrivages.create') }}" class="{{ $sales ? 'btn-secondary' : 'btn-primary' }}"><x-icon name="plus" /> Nouvelle facture fournisseur</a>
            @endcan
        </div>
    @endif

    <section class="mt-7">
        <h2 class="mb-3 text-base font-semibold text-slate-900">À faire</h2>
        @if ($tasks->isEmpty())
            <p class="flex items-center gap-3 rounded-field border border-slate-200 bg-white px-4 py-4 text-sm text-slate-600"><x-icon name="check" class="text-green-700" />Rien en attente pour le moment.</p>
        @else
            <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
                @foreach ($tasks as $task)
                    <li>
                        <a href="{{ $task[4] }}" class="flex min-h-14 items-center gap-3 px-4 py-2.5 hover:bg-slate-50 active:bg-slate-100">
                            <x-badge :tone="$task[0]" class="h-8 min-w-8 justify-center text-sm tabular">{{ $task[1] }}</x-badge>
                            <span class="min-w-0 flex-1 text-sm font-medium text-slate-900">{{ $task[1] > 1 ? $task[3] : $task[2] }}</span>
                            @isset($task[5])<span class="text-sm font-semibold whitespace-nowrap text-slate-900 tabular">{{ $task[5] }}</span>@endisset
                            <x-icon name="chevron-right" class="size-4 text-slate-400" />
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    @if ($shop)
        <section class="mt-7">
            <h2 class="mb-3 text-base font-semibold text-slate-900">{{ $shop->displayName() }}</h2>
            <dl class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white text-sm">
                <div class="flex gap-3 px-4 py-3">
                    <dt class="flex w-24 shrink-0 items-center gap-2 text-slate-600"><x-icon name="map-pin" class="size-4" />Adresse</dt>
                    <dd class="text-slate-900">{{ $shop->address ?: 'Non renseignée' }}</dd>
                </div>
                <div class="flex gap-3 px-4 py-3">
                    <dt class="flex w-24 shrink-0 items-center gap-2 text-slate-600"><x-icon name="phone" class="size-4" />Numéros</dt>
                    <dd class="tabular text-slate-900">{{ collect([$shop->phone_1, $shop->phone_2])->filter()->map(fn ($n) => \App\Support\Phone::format($n))->implode(' · ') ?: 'Non renseignés' }}</dd>
                </div>
            </dl>
        </section>
    @elseif ($user->isPatron())
        <section class="mt-7">
            <div class="mb-1 flex items-center justify-between gap-3">
                <h2 class="text-base font-semibold text-slate-900">Boutiques</h2>
                <a href="{{ route('boutiques.create') }}" class="-mr-2 inline-flex h-11 items-center gap-1.5 rounded-field px-2 text-sm font-semibold text-primary hover:underline"><x-icon name="plus" class="size-4" />Ajouter</a>
            </div>

            @if ($shops->isEmpty())
                <div class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center">
                    <p class="text-sm font-medium text-slate-900">Aucune boutique pour l'instant.</p>
                    <p class="mt-1 text-sm text-slate-600">Commencez par créer la boutique d'Abengourou.</p>
                    <a href="{{ route('boutiques.create') }}" class="btn-primary mt-4"><x-icon name="plus" />Créer une boutique</a>
                </div>
            @else
                <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
                    @foreach ($shops as $s)
                        @php
                            $p = $perShop[$s->id];
                            $alerts = array_filter([
                                $p['late'] ? $p['late'].($p['late'] > 1 ? ' crédits' : ' crédit').' en retard' : null,
                                $p['alert'] ? $p['alert'].($p['alert'] > 1 ? ' transferts' : ' transfert').' en alerte' : null,
                                $p['below'] ? $p['below'].($p['below'] > 1 ? ' accessoires' : ' accessoire').' sous le seuil' : null,
                            ]);
                            $calm = $p['transit'] - $p['alert'];
                        @endphp
                        <li>
                            <form method="POST" action="{{ route('shop-context.update') }}">
                                @csrf
                                <button name="shop_id" value="{{ $s->id }}" class="flex w-full cursor-pointer items-center gap-3 px-4 py-3 text-left hover:bg-slate-50 active:bg-slate-100">
                                    <span class="min-w-0 flex-1 text-sm">
                                        <span class="block text-base font-medium text-slate-900">{{ $s->displayName() }}</span>
                                        <span class="block text-slate-700 tabular">{{ $p['sales'] }} {{ $p['sales'] > 1 ? 'ventes' : 'vente' }} aujourd'hui{{ $p['sales'] > 0 ? ', '.fcfa($p['total']) : '' }}</span>
                                        <span class="block text-slate-600 tabular">Tiroir {{ fcfa($p['drawer']) }}, coffre {{ fcfa($p['safe']) }}</span>
                                        @if ($alerts)<span class="block font-medium text-red-700">{{ ucfirst(implode(', ', $alerts)) }}</span>@endif
                                        @if ($calm > 0)<span class="block text-slate-600">{{ $calm }} {{ $calm > 1 ? 'transferts' : 'transfert' }} en transit</span>@endif
                                    </span>
                                    <span class="text-sm font-medium text-primary">Consulter</span><x-icon name="chevron-right" class="size-4 text-primary" />
                                </button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endif
</x-layouts.app>
