@props(['state'])
@php
    $classes = match ($state) {
        \App\Enums\PurchaseState::EnRetard => 'bg-red-100 text-red-800',
        \App\Enums\PurchaseState::Partiel => 'bg-amber-100 text-amber-900',
        \App\Enums\PurchaseState::APayer => 'bg-blue-100 text-blue-800',
        \App\Enums\PurchaseState::Paye => 'bg-green-100 text-green-800',
    };
@endphp
<span class="inline-flex shrink-0 items-center rounded px-2 py-0.5 text-xs font-semibold {{ $classes }}">{{ $state->label() }}</span>
