@props(['return'])
@php
    $alert = $return->isAlert();
    $classes = match (true) {
        $alert => 'bg-red-100 text-red-800',
        $return->status === \App\Enums\SupplierReturnStatus::Envoye => 'bg-blue-100 text-blue-800',
        $return->status === \App\Enums\SupplierReturnStatus::Annule => 'bg-slate-100 text-slate-600',
        default => 'bg-green-100 text-green-800',
    };
@endphp
<span class="inline-flex shrink-0 items-center rounded px-2 py-0.5 text-xs font-semibold {{ $classes }}">{{ $alert ? 'En alerte' : $return->status->label() }}</span>
