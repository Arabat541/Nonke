@props(['sale'])
{{-- Un crédit montre son propre état : jamais « Payée » tant qu'il reste un solde. --}}
@if ($sale->isCredit())
    <x-credits.status :plan="$sale->creditPlan->setRelation('sale', $sale)" />
@else
@php
    $classes = match ($sale->status) {
        \App\Enums\SaleStatus::Payee => 'bg-green-100 text-green-800',
        \App\Enums\SaleStatus::EnAttente => 'bg-amber-100 text-amber-900',
        \App\Enums\SaleStatus::Refusee => 'bg-red-100 text-red-800',
        \App\Enums\SaleStatus::AEncaisser => 'bg-blue-100 text-blue-800',
        default => 'bg-slate-100 text-slate-600',
    };
@endphp
<span class="inline-flex shrink-0 items-center rounded px-2 py-0.5 text-xs font-semibold {{ $classes }}">{{ $sale->status === \App\Enums\SaleStatus::Refusee && $sale->isTradeIn() ? 'Reprise refusée' : $sale->status->label() }}</span>
@endif
