@props(['afterSale'])
@php
    $tone = match ($afterSale->status) {
        \App\Enums\AfterSaleStatus::Ouvert => 'warning',
        \App\Enums\AfterSaleStatus::EnReparation => 'info',
        \App\Enums\AfterSaleStatus::Termine => 'success',
        default => 'neutral',
    };
@endphp
<x-badge :tone="$tone">{{ $afterSale->status->label() }}@if ($afterSale->decision && $afterSale->status === \App\Enums\AfterSaleStatus::Termine) · {{ $afterSale->decisionLabel() }}@endif</x-badge>
