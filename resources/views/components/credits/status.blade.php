@props(['plan'])
@php
    [$label, $classes] = match (true) {
        $plan->state === \App\Enums\CreditState::EnPreparation && $plan->sale->status === \App\Enums\SaleStatus::Refusee => ['Refusé', 'bg-red-100 text-red-800'],
        $plan->state === \App\Enums\CreditState::EnPreparation && $plan->awaitsSignature() => ['À signer', 'bg-blue-100 text-blue-800'],
        $plan->state === \App\Enums\CreditState::EnPreparation => ['Attend un accord', 'bg-amber-100 text-amber-900'],
        $plan->isInDefault() => ['En défaut', 'bg-red-700 text-white'],
        $plan->isLate() => ['En retard', 'bg-red-100 text-red-800'],
        $plan->isRunning() => ['Crédit en cours', 'bg-blue-100 text-blue-800'],
        $plan->state === \App\Enums\CreditState::Solde => ['Crédit soldé', 'bg-green-100 text-green-800'],
        default => ['Crédit '.mb_strtolower($plan->state->label()), 'bg-slate-100 text-slate-600'],
    };
@endphp
<span class="inline-flex shrink-0 items-center rounded px-2 py-0.5 text-xs font-semibold {{ $classes }}">{{ $label }}</span>
