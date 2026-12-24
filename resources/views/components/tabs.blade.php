@props(['tabs', 'current', 'route', 'param' => 'onglet', 'label' => 'Onglets'])
{{-- Onglets qui passent à la ligne : aucun n'est caché hors de l'écran. La clé vide donne l'adresse sans paramètre. --}}
<nav class="mb-4 flex flex-wrap gap-1 rounded-field border border-slate-200 bg-white p-1 sm:w-fit" aria-label="{{ $label }}">
    @foreach ($tabs as $key => $text)
        @php $active = (string) $key === (string) $current; @endphp
        <a href="{{ route($route, $key === '' ? [] : [$param => $key]) }}" @class(['flex h-11 grow items-center justify-center rounded px-3 text-sm font-medium sm:px-4', 'bg-primary text-white' => $active, 'text-slate-700 hover:bg-slate-100 active:bg-slate-200' => ! $active])
           @if ($active) aria-current="page" @endif>{{ $text }}</a>
    @endforeach
</nav>
