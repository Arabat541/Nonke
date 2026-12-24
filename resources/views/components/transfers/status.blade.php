@props(['transfer'])
@php
    $alert = $transfer->isAlert();
    $tone = match (true) {
        $alert => 'danger',
        $transfer->status === \App\Enums\TransferStatus::ARegler => 'warning',
        $transfer->status === \App\Enums\TransferStatus::EnTransit => 'info',
        $transfer->status === \App\Enums\TransferStatus::Annule => 'neutral',
        default => 'success',
    };
@endphp
<x-badge :tone="$tone">{{ $alert ? 'En alerte' : $transfer->status->label() }}</x-badge>
