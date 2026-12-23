@php
    use App\Support\Reports\Chart;
    use App\Support\Reports\Section;
    $labels = array_column($trend->steps, 'label');
    $chart = fn (array $series, string $type, bool $bars = false) => new Chart($labels,
        array_map(fn ($key, $name) => ['name' => $name, 'values' => array_column($trend->steps, $key)], array_keys($series), $series), $type, $bars);
@endphp
<x-layouts.app :title="$report->title()">
    <x-page-header :title="$report->title()" :subtitle="$trend->period->text().'.'" :back="route('rapports.index')" />
    @include('reports._filters')

    <section class="mb-6">
        <h2 class="mb-2 text-base font-semibold text-slate-900">À surveiller</h2>
        @if ($trend->signals === [])
            <p class="rounded-field border border-slate-200 bg-white px-4 py-3 text-sm text-slate-600">Rien de particulier à signaler sur cette période.</p>
        @else
            <ul class="divide-y divide-amber-100 rounded-field border border-amber-200 bg-amber-50">
                @foreach ($trend->signals as $signal)
                    <li class="px-4 py-3 text-sm text-amber-950">
                        {{ $signal['text'] }}
                        @if (in_array($signal['report'], $readable, true))<a href="{{ route('rapports.show', [$signal['report']] + $links) }}" class="font-semibold underline">Voir le détail</a>@endif
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <section class="mb-6">
        <h2 class="mb-2 text-base font-semibold text-slate-900">L'essentiel</h2>
        <dl class="grid grid-cols-2 gap-3 lg:grid-cols-3">
            @foreach ($trend->kpis as $kpi)
                @php $up = $kpi['change'] !== null && $kpi['change'] != 0 ? $kpi['change'] > 0 : null; @endphp
                <div class="rounded-field border border-slate-200 bg-white px-3 py-3 sm:px-4">
                    <dt class="text-sm text-slate-600">{{ $kpi['label'] }}</dt>
                    <dd class="tabular mt-0.5 text-lg font-semibold text-slate-900 sm:text-xl">{{ fcfa($kpi['value']) }}</dd>
                    <dd class="mt-0.5 text-sm">
                        @if ($kpi['change'] !== null)
                            <span @class(['tabular font-semibold', 'text-slate-700' => $up === null || $kpi['upIsGood'] === null, 'text-green-700' => $up !== null && $kpi['upIsGood'] === $up, 'text-red-700' => $up !== null && $kpi['upIsGood'] === ! $up])>{{ $up === null ? '=' : ($up ? '▲' : '▼') }} {{ Section::format(abs($kpi['change']), 'percent') }}</span>
                            <span class="tabular text-slate-500">avant : {{ fcfa($kpi['before']) }}</span>
                        @elseif ($kpi['before'] !== 0)
                            <span class="tabular text-slate-500">avant : {{ fcfa($kpi['before']) }}</span>
                        @else
                            <span class="text-slate-500">Pas encore de comparaison</span>
                        @endif
                    </dd>
                    @if ($kpi['detail'])<dd class="mt-0.5 text-sm text-slate-500">{{ $kpi['detail'] }}</dd>@endif
                </div>
            @endforeach
        </dl>
        <p class="mt-2 max-w-prose text-sm text-slate-600">Résultat estimé : bénéfice et pénalités encaissées, moins les dépenses payées par la caisse, corrigé des écarts de caisse. Une dépense payée hors caisse n'y est pas.</p>
    </section>

    @foreach ([
        'Vend-on plus ?' => [
            ['Montant des ventes', $chart(['sales' => 'Ventes'], 'money', true), 'sales'],
            ['Téléphones remis', $chart(['cashSales' => 'Comptant', 'trades' => 'Troc', 'credits' => 'Crédit'], 'int', true), null],
        ],
        'Gagne-t-on plus ?' => [
            ['Bénéfice, dépenses et résultat', $chart(['profit' => 'Bénéfice', 'expenses' => 'Dépenses', 'result' => 'Résultat estimé'], 'money'), 'profit'],
            ['Marge, en % des ventes', $chart(['margin' => 'Marge'], 'percent'), null],
        ],
        'L\'argent rentre-t-il, les dettes grossissent-elles ?' => [
            ['Encaissé auprès des clients', $chart(['income' => 'Encaissé'], 'money', true), 'income'],
            ['Dettes à la fin de chaque période', $chart(['customerDebt' => 'Clients', 'supplierDebt' => 'Fournisseurs'], 'money'), 'debts'],
        ],
        'Le stock suit-il les ventes ?' => [
            ['Valeur du stock', $chart(['stockValue' => 'Stock'], 'money'), 'stock'],
            ['Appareils en boutique', $chart(['stockDevices' => 'Appareils'], 'int'), 'flows'],
        ],
    ] as $question => $charts)
        <section class="mb-6">
            <h2 class="mb-2 text-base font-semibold text-slate-900">{{ $question }}</h2>
            <div class="grid items-start gap-3 lg:grid-cols-2">
                @foreach ($charts as [$title, $drawing, $table])
                    <x-reports.chart :$title :chart="$drawing" :table="$table ? $tables[$table] : null" :note="$table ? $tables[$table]->note : null" />
                @endforeach
            </div>
        </section>
    @endforeach

    @if ($trend->coverage !== null)
        <p class="mb-6 max-w-prose text-sm text-slate-700">Au rythme des 30 derniers jours, les appareils en vente couvrent <strong class="tabular">{{ Section::format($trend->coverage, 'int') }} {{ $trend->coverage > 1 ? 'jours' : 'jour' }}</strong> de ventes.</p>
    @endif

    <div class="space-y-8">
        @foreach (['models', 'dormant', ...(count($trend->shops) > 1 ? ['shops'] : []), 'sellers', 'losses'] as $name)
            <x-reports.section :section="$tables[$name]" />
        @endforeach
    </div>
</x-layouts.app>
