@props(['afterSale'])
@php
    $classes = match ($afterSale->status) {
        \App\Enums\AfterSaleStatus::Ouvert => 'bg-amber-100 text-amber-900',
        \App\Enums\AfterSaleStatus::EnReparation => 'bg-blue-100 text-blue-800',
        \App\Enums\AfterSaleStatus::Termine => 'bg-green-100 text-green-800',
        default => 'bg-slate-100 text-slate-600',
    };
@endphp
<span class="inline-flex shrink-0 items-center rounded px-2 py-0.5 text-xs font-semibold {{ $classes }}">{{ $afterSale->status->label() }}@if ($afterSale->decision && $afterSale->status === \App\Enums\AfterSaleStatus::Termine) · {{ $afterSale->decision->label() }}@endif</span>
