@props(['return'])
@php
    $alert = $return->isAlert();
    $tone = match (true) {
        $alert => 'danger',
        $return->status === \App\Enums\SupplierReturnStatus::Envoye => 'info',
        $return->status === \App\Enums\SupplierReturnStatus::Annule => 'neutral',
        default => 'success',
    };
@endphp
<x-badge :tone="$tone">{{ $alert ? 'En alerte' : $return->status->label() }}</x-badge>
