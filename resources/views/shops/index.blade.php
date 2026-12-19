<x-layouts.app title="Boutiques">
    <x-page-header title="Boutiques" :subtitle="$active->count().' '.($active->count() > 1 ? 'boutiques actives' : 'boutique active')">
        <x-slot:actions>
            <a href="{{ route('boutiques.create') }}" class="btn-primary"><x-icon name="plus" /><span class="hidden sm:inline">Nouvelle boutique</span><span class="sm:hidden">Ajouter</span></a>
        </x-slot:actions>
    </x-page-header>

    @if ($active->isEmpty())
        <div class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center">
            <p class="text-sm font-medium text-slate-900">Aucune boutique active.</p>
            <p class="mt-1 text-sm text-slate-600">Créez la première boutique pour y rattacher un gérant et des vendeurs.</p>
        </div>
    @else
        @include('shops._list', ['shops' => $active])
    @endif

    @if ($archived->isNotEmpty())
        <h2 class="mt-8 mb-3 text-sm font-semibold uppercase tracking-wide text-slate-500">Archivées</h2>
        @include('shops._list', ['shops' => $archived])
    @endif
</x-layouts.app>
