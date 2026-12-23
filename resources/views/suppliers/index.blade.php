<x-layouts.app title="Fournisseurs">
    <x-page-header title="Fournisseurs" :subtitle="$suppliers->total().' '.($suppliers->total() > 1 ? 'fiches' : 'fiche')">
        @can('fournisseurs.gerer')
            <x-slot:actions>
                <a href="{{ route('fournisseurs.create') }}" class="btn-primary"><x-icon name="plus" /><span class="hidden sm:inline">Nouveau fournisseur</span><span class="sm:hidden">Ajouter</span></a>
            </x-slot:actions>
        @endcan
    </x-page-header>

    <form method="GET" action="{{ route('fournisseurs.index') }}" class="mb-4 flex gap-2">
        <input type="search" name="q" value="{{ $q }}" placeholder="Nom ou numéro" class="field-input flex-1" aria-label="Rechercher un fournisseur">
        @if ($sort !== 'nom')<input type="hidden" name="tri" value="{{ $sort }}">@endif
        <button type="submit" class="btn-secondary">Chercher</button>
    </form>

    @if ($showMoney)
        <nav class="mb-4 flex items-center gap-1 text-sm" aria-label="Trier">
            <span class="mr-1 text-slate-500">Trier par</span>
            @foreach (['nom' => 'Nom', 'solde' => 'Reste dû', 'retard' => 'Retard'] as $key => $label)
                <a href="{{ route('fournisseurs.index', array_filter(['q' => $q, 'tri' => $key === 'nom' ? null : $key])) }}"
                   @class(['flex h-10 items-center rounded px-3 font-medium', 'bg-primary-light text-primary-dark' => $sort === $key, 'text-slate-700 hover:bg-slate-100' => $sort !== $key])
                   @if ($sort === $key) aria-current="true" @endif>{{ $label }}</a>
            @endforeach
        </nav>
        @if ($allShops)<p class="mb-3 text-sm text-slate-600">Totaux de toutes les boutiques.</p>@endif
    @endif

    @if ($suppliers->isEmpty())
        <div class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center">
            <p class="text-sm font-medium text-slate-900">{{ $q !== '' ? 'Aucun fournisseur ne correspond.' : 'Aucun fournisseur pour le moment.' }}</p>
        </div>
    @else
        <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
            @foreach ($suppliers as $s)
                <li>
                    <a href="{{ route('fournisseurs.show', $s) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
                        <div class="min-w-0 flex-1">
                            <p @class(['truncate text-sm font-medium', 'text-slate-900' => ! $s->isArchived(), 'text-slate-500' => $s->isArchived()])>{{ $s->name }}@if ($s->isArchived()) <span class="font-normal">(archivé)</span>@endif</p>
                            <p class="mt-0.5 truncate text-xs text-slate-500 tabular">{{ collect([\App\Support\Phone::format($s->phone), $s->city])->filter()->implode(' · ') }}</p>
                        </div>
                        @if ($showMoney)
                            <div class="shrink-0 text-right text-sm tabular">
                                @if ($s->due > 0)<p class="font-medium text-slate-900"><span class="sr-only">Reste dû </span>{{ fcfa((int) $s->due) }}</p>@endif
                                @if ($s->late > 0)<p class="text-xs font-medium text-red-700">En retard {{ fcfa((int) $s->late) }}</p>@endif
                                @if ($s->credit > 0)<p class="text-xs font-medium text-green-800">Avoir {{ fcfa((int) $s->credit) }}</p>@endif
                                @if ($s->due <= 0 && $s->credit <= 0)<p class="text-xs text-slate-500">Rien à payer</p>@endif
                            </div>
                        @endif
                        <x-icon name="chevron-right" class="size-4 text-slate-400" />
                    </a>
                </li>
            @endforeach
        </ul>
        <div class="mt-4">{{ $suppliers->links() }}</div>
    @endif
</x-layouts.app>
