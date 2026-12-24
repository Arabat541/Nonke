<x-layouts.app title="Retours fournisseur">
    <x-page-header title="Retours fournisseur">
        <x-slot:actions>@include('stock._new', ['active' => 'returns'])</x-slot:actions>
    </x-page-header>
    @include('stock._tabs', ['active' => 'returns'])

    <nav class="mb-4 flex gap-4 border-b border-slate-200" aria-label="Retours">
        @foreach ($tabs as $key => $label)
            <a href="{{ route('retours-fournisseur.index', ['onglet' => $key]) }}" @class(['-mb-px flex h-11 items-center border-b-2 px-1 text-sm font-medium', 'border-primary text-primary' => $tab === $key, 'border-transparent text-slate-600 hover:text-slate-900' => $tab !== $key])
               @if ($tab === $key) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>

    @if ($returns->isEmpty())
        <div class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center text-sm text-slate-600">{{ $tab === 'cours' ? 'Aucun retour en attente de réponse.' : 'Aucun retour clos ou annulé.' }}</div>
    @else
        @include('supplier-returns._list', ['withSupplier' => true])
        <div class="mt-4">{{ $returns->links() }}</div>
    @endif
</x-layouts.app>
