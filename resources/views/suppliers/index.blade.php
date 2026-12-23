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
        <button type="submit" class="btn-secondary">Chercher</button>
    </form>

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
                        <x-icon name="chevron-right" class="size-4 text-slate-400" />
                    </a>
                </li>
            @endforeach
        </ul>
        <div class="mt-4">{{ $suppliers->links() }}</div>
    @endif
</x-layouts.app>
