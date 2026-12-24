@props(['sale'])
{{-- Un crédit montre son propre état : jamais « Payée » tant qu'il reste un solde. --}}
@if ($sale->isCredit())
    <x-credits.status :plan="$sale->creditPlan->setRelation('sale', $sale)" />
@else
@php
    $tone = match ($sale->status) {
        \App\Enums\SaleStatus::Payee => 'success',
        \App\Enums\SaleStatus::EnAttente => 'warning',
        \App\Enums\SaleStatus::Refusee => 'danger',
        \App\Enums\SaleStatus::AEncaisser => 'info',
        default => 'neutral',
    };
@endphp
<x-badge :tone="$tone">{{ $sale->status === \App\Enums\SaleStatus::Refusee && $sale->isTradeIn() ? 'Reprise refusée' : $sale->status->label() }}</x-badge>
@endif
