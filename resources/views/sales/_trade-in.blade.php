{{-- Téléphone repris dans un troc : évaluation, calcul, déclaration. Le prix de reprise est connu du client : montré à tous. --}}
@php $defects = $trade->checks->filter(fn ($c) => ! $c->isBlocking() && $c->answer !== 'correct'); @endphp
<h2 class="mb-3 text-base font-semibold text-slate-900">Ancien téléphone du client</h2>
<section class="mb-6 rounded-field border border-slate-200 bg-white text-sm">
    <div class="px-4 py-3">
        <p class="font-medium text-slate-900">
            @if ($tradedVisible)<a href="{{ route('appareils.show', $trade->device_id) }}" class="tap underline decoration-slate-300">{{ $trade->label }}</a>@else{{ $trade->label }}@endif
        </p>
        <p class="mt-0.5 text-xs text-slate-500">
            @if ($trade->color){{ $trade->color }} · @endif
            {{ match (true) {
                $trade->returned_at !== null => 'Rendu au client le '.$trade->returned_at->format('d/m/Y'),
                $trade->device_id === null && $sale->status->isOpen() => 'Encore chez le client : il entre en stock à l\'encaissement',
                $trade->device_id === null => 'Resté chez le client',
                $returnable !== null => 'En boutique · '.$returnable->status->label(),
                default => 'N\'est plus en boutique',
            } }}
        </p>
    </div>
    <dl class="space-y-1 border-t border-slate-100 px-4 py-3 tabular">
        <div class="flex justify-between gap-3"><dt class="text-slate-500">Valeur de départ</dt><dd class="text-slate-900">{{ fcfa($trade->starting_value) }}</dd></div>
        @foreach ($defects as $check)
            <div class="flex justify-between gap-3"><dt class="text-slate-500">{{ $check->pointLabel() }} · {{ mb_strtolower($check->answerLabel()) }}</dt><dd class="text-slate-900">− {{ fcfa($check->deduction) }}</dd></div>
        @endforeach
        @if ($defects->isEmpty())<div class="text-slate-500">Aucun défaut noté.</div>@endif
        <div class="flex justify-between gap-3 border-t border-slate-100 pt-1"><dt class="text-slate-500">Prix suggéré</dt><dd class="text-slate-900">{{ fcfa($trade->suggested_price) }}</dd></div>
        <div class="flex justify-between gap-3 font-semibold"><dt class="text-slate-900">Prix de reprise</dt><dd class="text-slate-900">{{ fcfa($trade->final_price) }}</dd></div>
    </dl>
    <p class="border-t border-slate-100 px-4 py-3 text-xs text-slate-500">Compte libéré, téléphone réparable, boîte d'origine conforme et aucun crédit en cours : vérifiés. Le client a déclaré que le téléphone est à lui, non volé et sans crédit chez un tiers, le {{ $trade->declared_at->format('d/m/Y à H:i') }}, devant {{ $trade->declaredTo?->name }}.</p>
</section>
