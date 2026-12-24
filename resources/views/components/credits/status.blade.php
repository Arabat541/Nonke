@props(['plan'])
@php
    [$label, $tone] = match (true) {
        $plan->state === \App\Enums\CreditState::EnPreparation && $plan->sale->status === \App\Enums\SaleStatus::Refusee => ['Refusé', 'danger'],
        $plan->state === \App\Enums\CreditState::EnPreparation && $plan->awaitsSignature() => ['À signer', 'info'],
        $plan->state === \App\Enums\CreditState::EnPreparation => ['Attend un accord', 'warning'],
        $plan->isInDefault() => ['En défaut', 'critical'],
        $plan->isLate() => ['En retard', 'danger'],
        $plan->isRunning() => ['Crédit en cours', 'info'],
        $plan->state === \App\Enums\CreditState::Solde => ['Crédit soldé', 'success'],
        default => ['Crédit '.mb_strtolower($plan->state->label()), 'neutral'],
    };
@endphp
<x-badge :tone="$tone">{{ $label }}</x-badge>
