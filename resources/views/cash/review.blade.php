<x-layouts.app title="Vérifier le comptage">
    <x-page-header title="Vérifier le comptage" :back="route('caisse.closings.show', $closing)"
                   :subtitle="'Compté par '.$closing->counter?->name.' le '.$closing->counted_at->format('d/m/Y à H:i')" />

    @include('cash._errors')

    <p class="mb-3 text-sm text-slate-600">Contrôlez sur place les espèces du tiroir et le téléphone mobile money de la boutique.</p>
    <div class="mb-4">@include('cash._amounts')</div>
    @if ($closing->note)
        <p class="mb-4 rounded-field border border-slate-200 bg-white px-4 py-3 text-sm text-slate-900"><span class="text-slate-500">Note du comptage :</span> {{ $closing->note }}</p>
    @endif

    {{-- Garde sans désactiver les boutons : le bouton appuyé doit garder sa valeur (decision) dans l'envoi. --}}
    <form method="POST" action="{{ route('caisse.review.store', $closing) }}" class="space-y-4 rounded-field border border-slate-200 bg-white p-4"
          x-data="{ sending: false }" @submit="if (sending) { $event.preventDefault() } sending = true">
        @csrf
        <div>
            <label for="f-note" class="field-label">Motif du renvoi <span class="font-normal text-slate-500">(obligatoire pour un recomptage)</span></label>
            <input id="f-note" name="note" value="{{ old('note') }}" class="field-input" maxlength="255" autocomplete="off">
        </div>
        <div class="flex flex-col gap-3 sm:flex-row">
            <button name="decision" value="valider" class="btn-primary">Valider le comptage</button>
            <button name="decision" value="recompter" class="btn-danger">Renvoyer au recomptage</button>
        </div>
    </form>
</x-layouts.app>
