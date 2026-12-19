<x-layouts.app title="Compter la caisse">
    <x-page-header :title="($recount ?? null) ? 'Recompter la caisse' : 'Compter la caisse'" :back="route('caisse.index')" />

    @if ($needsShop)
        @include('cash._needs-shop')
    @else
        @include('cash._errors')

        @if ($recount)
            <div role="alert" class="mb-4 rounded-field border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                Comptage renvoyé au recomptage : {{ $recount->recount_note }}
            </div>
        @endif
        @if ($pendingSales > 0)
            <div role="status" class="mb-4 rounded-field border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-900">
                {{ $pendingSales }} {{ $pendingSales > 1 ? 'ventes en attente ne sont pas encore encaissées' : 'vente en attente n\'est pas encore encaissée' }} : leur argent ne compte pas dans la caisse.
            </div>
        @endif

        <form method="POST" action="{{ route('caisse.count.store') }}" class="space-y-5 rounded-field border border-slate-200 bg-white p-4" x-data="{ sending: false }" @submit="sending = true">
            @csrf
            <p class="text-sm text-slate-600">Comptez les espèces du tiroir et, pour chaque réseau, le montant reçu d'après le téléphone de la boutique.</p>

            @include('cash._buckets', ['key' => 'counted', 'buckets' => $buckets])

            @if ($errors->has('note') || old('note'))
                <div>
                    <label for="f-note" class="field-label">Note sur l'écart</label>
                    <textarea id="f-note" name="note" rows="2" maxlength="500" class="field-input" required>{{ old('note') }}</textarea>
                </div>
            @endif

            <button type="submit" class="btn-primary w-full sm:w-auto" :disabled="sending">Enregistrer le comptage</button>
        </form>
    @endif
</x-layouts.app>
