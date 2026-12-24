<x-layouts.app title="Factures fournisseurs">
    <x-page-header title="Factures fournisseurs">
        <x-slot:actions>@include('stock._new', ['active' => 'purchases'])</x-slot:actions>
    </x-page-header>
    @include('stock._tabs', ['active' => 'purchases'])

    <form method="GET" action="{{ route('arrivages.index') }}" class="mb-4 space-y-2 rounded-field border border-slate-200 bg-white p-3">
        <div class="flex gap-2">
            <label for="f-q" class="sr-only">Rechercher une facture</label>
            <input id="f-q" type="search" name="q" value="{{ $q }}" placeholder="N° ou fournisseur" class="field-input min-w-0 flex-1" autocomplete="off">
            <button class="btn-secondary shrink-0">Chercher</button>
        </div>
        @if ($showMoney)
            <label for="f-etat" class="sr-only">État</label>
            <select id="f-etat" name="etat" class="field-input" onchange="this.form.submit()">
                <option value="">Tous les états</option>
                @foreach (\App\Enums\PurchaseState::cases() as $case)
                    <option value="{{ $case->value }}" @selected($state === $case)>{{ $case->label() }}</option>
                @endforeach
            </select>
        @endif
        @if ($q !== '' || $state)
            <a href="{{ route('arrivages.index') }}" class="inline-flex h-11 items-center text-sm font-medium text-slate-600 hover:underline">Effacer les filtres</a>
        @endif
    </form>

    @if ($purchases->isEmpty())
        <div class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center">
            <p class="text-sm font-medium text-slate-900">{{ $q !== '' || $state ? 'Aucune facture ne correspond.' : 'Aucune facture pour le moment.' }}</p>
        </div>
    @else
        @include('purchases._list', ['withSupplier' => true])
        <div class="mt-4">{{ $purchases->links() }}</div>
    @endif
</x-layouts.app>
