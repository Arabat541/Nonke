@props(['tone' => 'neutral'])
{{-- Étiquette d'état : même forme et mêmes couleurs sur tous les écrans. --}}
<span {{ $attributes->class(['inline-flex shrink-0 items-center rounded px-2 py-0.5 text-xs font-semibold', match ($tone) {
    'success' => 'bg-green-100 text-green-800',
    'info' => 'bg-blue-100 text-blue-800',
    'warning' => 'bg-amber-100 text-amber-900',
    'danger' => 'bg-red-100 text-red-800',
    'critical' => 'bg-red-700 text-white',
    default => 'bg-slate-100 text-slate-700',
}]) }}>{{ $slot }}</span>
