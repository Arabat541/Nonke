@props(['transfer'])
@php
    $alert = $transfer->isAlert();
    $classes = match (true) {
        $alert => 'bg-red-100 text-red-800',
        $transfer->status === \App\Enums\TransferStatus::ARegler => 'bg-amber-100 text-amber-900',
        $transfer->status === \App\Enums\TransferStatus::EnTransit => 'bg-blue-100 text-blue-800',
        $transfer->status === \App\Enums\TransferStatus::Annule => 'bg-slate-100 text-slate-600',
        default => 'bg-green-100 text-green-800',
    };
@endphp
<span class="inline-flex shrink-0 items-center rounded px-2 py-0.5 text-xs font-semibold {{ $classes }}">{{ $alert ? 'En alerte' : $transfer->status->label() }}</span>
