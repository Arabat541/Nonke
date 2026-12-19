<x-layouts.app title="Clients">
    <x-page-header title="Clients" :subtitle="$customers->total().' '.($customers->total() > 1 ? 'fiches' : 'fiche')">
        <x-slot:actions>
            <a href="{{ route('clients.create') }}" class="btn-primary"><x-icon name="plus" /><span class="hidden sm:inline">Nouveau client</span><span class="sm:hidden">Ajouter</span></a>
        </x-slot:actions>
    </x-page-header>

    <form method="GET" action="{{ route('clients.index') }}" class="mb-4 flex gap-2">
        <input type="search" name="q" value="{{ $q }}" placeholder="Nom ou numéro" class="field-input flex-1" aria-label="Rechercher un client">
        <button type="submit" class="btn-secondary">Chercher</button>
    </form>

    @if ($customers->isEmpty())
        <div class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center">
            <p class="text-sm font-medium text-slate-900">{{ $q !== '' ? 'Aucun client ne correspond.' : 'Aucun client pour le moment.' }}</p>
        </div>
    @else
        <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
            @foreach ($customers as $c)
                <li>
                    <a href="{{ route('clients.show', $c) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
                        <div class="min-w-0 flex-1">
                            <p @class(['truncate text-sm font-medium', 'text-slate-900' => ! $c->isArchived(), 'text-slate-500' => $c->isArchived()])>{{ $c->name }}@if ($c->isArchived()) <span class="font-normal">(archivé)</span>@endif</p>
                            <p class="mt-0.5 truncate text-xs text-slate-500 tabular">{{ \App\Support\Phone::format($c->phone) }}</p>
                        </div>
                        <x-icon name="chevron-right" class="size-4 text-slate-400" />
                    </a>
                </li>
            @endforeach
        </ul>
        <div class="mt-4">{{ $customers->links() }}</div>
    @endif
</x-layouts.app>
