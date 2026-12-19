@php
    $user = auth()->user();
    // Pendant un recomptage, le calculé reste caché à qui ne voit pas les soldes (comptage à l'aveugle).
    $revealed = $closing->status !== \App\Enums\CashClosingStatus::ARecompter || $user->canAny(\App\Http\Controllers\CashController::SEE_BALANCES);
@endphp
<x-layouts.app title="Clôture de caisse">
    <x-page-header title="Clôture de caisse" :back="route('caisse.index')" :subtitle="'Comptage du '.$closing->counted_at->format('d/m/Y à H:i')" />

    @include('cash._errors')

    <dl class="mb-6 grid grid-cols-2 gap-3 rounded-field border border-slate-200 bg-white p-4 text-sm sm:grid-cols-3">
        <div><dt class="text-slate-500">Statut</dt><dd class="font-medium text-slate-900">{{ $closing->status->label() }}</dd></div>
        <div><dt class="text-slate-500">Compté par</dt><dd class="font-medium text-slate-900">{{ $closing->counter?->name }}</dd></div>
        @if ($closing->verifier)
            <div><dt class="text-slate-500">Vérifié par</dt><dd class="font-medium text-slate-900">{{ $closing->verifier->name }} · {{ $closing->verified_at->format('d/m H:i') }}</dd></div>
        @endif
        @if ($closing->closer)
            <div><dt class="text-slate-500">Clôturé par</dt><dd class="font-medium text-slate-900">{{ $closing->closer->name }} · {{ $closing->closed_at->format('d/m H:i') }}</dd></div>
        @endif
        @if ($closing->note)
            <div class="col-span-2 sm:col-span-3"><dt class="text-slate-500">Note du comptage</dt><dd class="text-slate-900">{{ $closing->note }}</dd></div>
        @endif
        @if ($closing->recount_note)
            <div class="col-span-2 sm:col-span-3"><dt class="text-slate-500">Motif du renvoi au recomptage</dt><dd class="text-slate-900">{{ $closing->recount_note }}</dd></div>
        @endif
    </dl>

    @if ($revealed)
        <h2 class="mb-3 text-base font-semibold text-slate-900">Montants</h2>
        <div class="mb-6">@include('cash._amounts')</div>
    @endif

    <div class="mb-6 grid grid-cols-1 gap-3 sm:flex">
        @if ($canReview)
            <a href="{{ route('caisse.review', $closing) }}" class="btn-primary">Vérifier le comptage</a>
        @endif
        @if ($canRecount)
            <a href="{{ route('caisse.count') }}" class="btn-primary">Recompter la caisse</a>
        @endif
        @if ($canClose)
            <form method="POST" action="{{ route('caisse.close', $closing) }}" x-data="{ sending: false }"
                  @submit="if (! confirm('Clôturer la caisse ? Le compté passe au coffre.')) { $event.preventDefault(); return; } sending = true">
                @csrf
                <button class="btn-primary w-full sm:w-auto" :disabled="sending">Clôturer la caisse</button>
            </form>
        @endif
    </div>
</x-layouts.app>
