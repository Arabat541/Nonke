@props(['state'])
@php
    $tone = match ($state) {
        \App\Enums\PurchaseState::EnRetard => 'danger',
        \App\Enums\PurchaseState::Partiel => 'warning',
        \App\Enums\PurchaseState::APayer => 'info',
        \App\Enums\PurchaseState::Paye => 'success',
    };
@endphp
<x-badge :tone="$tone">{{ $state->label() }}</x-badge>
