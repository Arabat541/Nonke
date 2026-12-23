@php
    $types = array_filter([
        'vente' => ['ventes.create', 'Vente'], 'troc' => ['trocs.create', 'Troc'],
        'credit' => auth()->user()->can('credits.creer') ? ['credits.create', 'Crédit'] : null,
    ]);
@endphp
<nav @class(['mb-4 grid gap-1 rounded-field border border-slate-200 bg-white p-1 sm:inline-grid', 'grid-cols-3' => count($types) === 3, 'grid-cols-2' => count($types) === 2]) aria-label="Type de vente">
    @foreach ($types as $key => [$route, $label])
        <a href="{{ route($route) }}" @class(['flex h-10 items-center justify-center rounded px-6 text-sm font-medium', 'bg-primary text-white' => $active === $key, 'text-slate-700 hover:bg-slate-50' => $active !== $key])
           @if ($active === $key) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>
