@php
    $user = auth()->user();
    $tabs = array_filter([
        'devices' => ['stock.devices', 'Appareils'],
        'accessories' => ['stock.accessories', 'Accessoires'],
        'purchases' => \App\Support\SupplierAccess::seesSuppliers($user) ? ['arrivages.index', 'Factures'] : null,
        'returns' => $user->can('fournisseurs.retourner') ? ['retours-fournisseur.index', 'Retours'] : null,
    ]);
@endphp
<nav class="mb-4 flex rounded-field border border-slate-200 bg-white p-1 sm:w-fit sm:gap-1" aria-label="Type de stock">
    @foreach ($tabs as $key => [$route, $label])
        <a href="{{ route($route) }}" @class(['flex h-11 grow items-center justify-center rounded px-1.5 text-sm font-medium sm:px-4', 'bg-primary text-white' => $active === $key, 'text-slate-700 hover:bg-slate-100 active:bg-slate-200' => $active !== $key])
           @if ($active === $key) aria-current="page" @endif>{{ $label }}@if ($key === 'devices')<span class="ml-1.5 hidden tabular opacity-90 sm:inline">{{ $counts['devices'] }}</span>@elseif ($key === 'accessories' && $counts['below'] > 0)<span class="ml-1 rounded bg-amber-100 px-1.5 text-xs font-semibold text-amber-900 tabular" title="Sous le seuil d'alerte">{{ $counts['below'] }}<span class="sr-only"> sous le seuil d'alerte</span></span>@endif</a>
    @endforeach
</nav>
