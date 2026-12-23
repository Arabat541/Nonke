@props(['title', 'chart', 'note' => null, 'table' => null])
@php
    use App\Support\Reports\Chart;
    $last = count($chart->labels) - 1;
    $texts = $chart->texts();
@endphp
{{-- Graphique SVG. La ligne de valeurs sert de légende : dernier pas au départ, puis le pas touché ou survolé. --}}
<section class="rounded-field border border-slate-200 bg-white p-4" x-data="{ i: {{ $last }}, labels: {{ Js::from($chart->labels) }}, texts: {{ Js::from($texts) }} }" @mouseleave="i = {{ $last }}">
    <h3 class="text-sm font-semibold text-slate-900">{{ $title }}</h3>
    <div class="mt-1 flex flex-wrap gap-x-4 gap-y-0.5 text-sm text-slate-600" aria-live="off">
        <span class="tabular text-slate-500" x-text="labels[i]">{{ $chart->labels[$last] }}</span>
        @foreach ($chart->series as $n => $series)
            <span class="inline-flex items-center gap-1.5">
                <span class="size-2.5 shrink-0 rounded-full" style="background: {{ Chart::COLORS[$n] }}"></span>{{ $series['name'] }}
                <span class="tabular font-semibold text-slate-900" x-text="texts[i][{{ $n }}]">{{ $texts[$last][$n] }}</span>
            </span>
        @endforeach
    </div>
    <svg viewBox="0 0 {{ Chart::WIDTH }} {{ Chart::HEIGHT }}" class="mt-2 h-auto w-full" role="img" aria-label="{{ $title }}, valeurs dans le tableau ci-dessous">
        @foreach ($chart->ticks as $tick)
            <line x1="44" x2="{{ Chart::WIDTH - 8 }}" y1="{{ $tick['y'] }}" y2="{{ $tick['y'] }}" stroke="{{ $tick['value'] == 0 ? '#94a3b8' : '#e2e8f0' }}" stroke-width="1" />
            <text x="40" y="{{ $tick['y'] + 3 }}" text-anchor="end" font-size="9" fill="#475569">{{ $tick['label'] }}</text>
        @endforeach
        @foreach ($chart->labelled() as $i)
            <text x="{{ min($chart->x($i), Chart::WIDTH - 18) }}" y="{{ Chart::HEIGHT - 6 }}" text-anchor="middle" font-size="9" fill="#475569">{{ $chart->labels[$i] }}</text>
        @endforeach
        @if ($chart->bars)
            @foreach ($chart->labels as $i => $label)
                <g :opacity="i === {{ $i }} || i === {{ $last }} ? 1 : 0.55">
                    @foreach ($chart->stack($i) as $shape)<path d="{{ $shape['path'] }}" fill="{{ $shape['color'] }}" />@endforeach
                </g>
            @endforeach
        @else
            <line y1="8" y2="{{ Chart::HEIGHT - 22 }}" stroke="#94a3b8" stroke-width="1" x1="{{ $chart->x($last) }}" x2="{{ $chart->x($last) }}"
                  :x1="{{ $chart->x(0) }} + i * {{ $chart->slot() }}" :x2="{{ $chart->x(0) }} + i * {{ $chart->slot() }}" x-show="i !== {{ $last }}" x-cloak />
            @foreach ($chart->series as $n => $series)
                <path d="{{ $chart->line($n) }}" fill="none" stroke="{{ Chart::COLORS[$n] }}" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" />
                @foreach ($series['values'] as $i => $value)
                    @if ($value !== null)
                        <circle cx="{{ $chart->x($i) }}" cy="{{ $chart->y($value) }}" r="4" fill="{{ Chart::COLORS[$n] }}" stroke="#fff" stroke-width="2" x-show="i === {{ $i }}" @if ($i !== $last) x-cloak @endif />
                    @endif
                @endforeach
            @endforeach
        @endif
        @foreach ($chart->labels as $i => $label)
            <rect x="{{ $chart->x($i) - $chart->slot() / 2 }}" y="0" width="{{ $chart->slot() }}" height="{{ Chart::HEIGHT }}" fill="transparent" @mouseenter="i = {{ $i }}" @click="i = {{ $i }}" />
        @endforeach
    </svg>
    @if ($note)<p class="mt-1 text-sm text-slate-500">{{ $note }}</p>@endif
    @if ($table)
        <details class="mt-2">
            <summary class="flex h-10 cursor-pointer items-center text-sm font-medium text-primary">Voir les valeurs</summary>
            <x-reports.table :section="$table" :rows="$table->rows()" bare />
        </details>
    @endif
</section>
