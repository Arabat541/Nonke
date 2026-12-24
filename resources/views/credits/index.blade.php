<x-layouts.app title="Crédits">
    @if (session('credit_saved_shop'))
        <script>try { localStorage.removeItem('nonke.credit.{{ (int) session('credit_saved_shop') }}'); } catch (e) {}</script>
    @endif
    <x-page-header title="Crédits" subtitle="Contrats de la boutique, échéances et retards.">
        @can('credits.creer')
            <x-slot:actions>
                <a href="{{ route('credits.create') }}" class="btn-primary" aria-label="Nouveau crédit"><x-icon name="plus" /><span class="sm:hidden">Crédit</span><span class="hidden sm:inline">Nouveau crédit</span></a>
            </x-slot:actions>
        @endcan
    </x-page-header>

    <form method="GET" action="{{ route('credits.index') }}" class="mb-4 flex gap-2" role="search">
        <label for="f-q" class="sr-only">Client, numéro de contrat ou IMEI</label>
        <input id="f-q" name="q" value="{{ $q }}" class="field-input" placeholder="Client, contrat ou IMEI" autocomplete="off">
        <button class="btn-secondary">Chercher</button>
    </form>

    @if ($q === '')
        <x-tabs :tabs="$tabs" :current="$tab" route="credits.index" />
    @else
        <p class="mb-4 text-sm text-slate-600">Résultats pour « {{ $q }} ». <a href="{{ route('credits.index') }}" class="font-semibold link">Tout effacer</a></p>
    @endif

    @if ($plans->isEmpty())
        <div class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center text-sm text-slate-600">
            {{ $q !== '' ? 'Aucun crédit ne correspond.' : ['retard' => 'Aucun client en retard.', 'semaine' => 'Aucune échéance dans les 7 jours.', 'cours' => 'Aucun crédit en cours.', 'signer' => 'Aucun contrat à signer.', 'soldes' => 'Aucun crédit soldé.'][$tab] }}
        </div>
    @else
        <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
            @foreach ($plans as $plan)
                @include('credits._row', ['showCustomer' => true, 'remind' => in_array($tab, ['retard', 'semaine'], true)])
            @endforeach
        </ul>
        <div class="mt-4">{{ $plans->links() }}</div>
    @endif
</x-layouts.app>
