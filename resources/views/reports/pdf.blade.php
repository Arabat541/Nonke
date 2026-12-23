@php use App\Support\Reports\Section; $right = fn ($type) => in_array($type, ['money', 'int', 'percent'], true); @endphp
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        @page { margin: 12mm 10mm 14mm; }
        body { color: #111; font-family: DejaVu Sans, sans-serif; font-size: 8.5px; }
        h1 { margin: 0; color: #1D4ED8; font-size: 17px; }
        h2 { margin: 16px 0 4px; color: #1D4ED8; font-size: 11px; }
        p { margin: 2px 0; }
        .meta { padding-bottom: 6px; border-bottom: 1px solid #1D4ED8; }
        .note { color: #475569; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        th { padding: 3px; border-bottom: 1px solid #1D4ED8; text-align: left; }
        td { padding: 3px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
        .r { text-align: right; }
        .n { white-space: nowrap; }
        .total td { border-top: 1px solid #1D4ED8; border-bottom: 0; font-weight: bold; }
        .foot { position: fixed; bottom: -9mm; right: 0; color: #475569; }
        .foot:after { content: "Page " counter(page); }
    </style>
</head>
<body>
    <div class="foot"></div>
    <div class="meta">
        <h1>{{ $title }}</h1>
        @foreach ($header as $line)<p>{{ $line }}</p>@endforeach
    </div>
    @foreach ($sections as $section)
        <h2>{{ $section->title }}</h2>
        @if ($section->note)<p class="note">{{ $section->note }}</p>@endif
        @if ($section->count() === 0)
            <p>{{ $section->empty }}</p>
        @else
            @php
                // Un grand tableau coûte très cher à dompdf : des morceaux de même gabarit, colonnes fixes.
                $weights = array_map(fn ($c) => ['text' => 14, 'money' => 11, 'int' => 7, 'percent' => 7, 'date' => 9, 'datetime' => 12][$c[1]], $section->columns);
                $chunks = collect($section->rows())->chunk(25);
            @endphp
            @foreach ($chunks as $rows)
            <table>
                <colgroup>@foreach ($weights as $w)<col style="width: {{ round($w / array_sum($weights) * 100, 2) }}%">@endforeach</colgroup>
                <thead><tr>@foreach ($section->columns as [$label, $type])<th @class(['r' => $right($type)])>{{ $label }}</th>@endforeach</tr></thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr>@foreach ($section->columns as $key => [$label, $type])<td @class(['r' => $right($type), 'n' => $type !== 'text'])>{{ Section::format($row[$key] ?? null, $type) }}</td>@endforeach</tr>
                    @endforeach
                    @if ($loop->last && $section->total)
                        <tr class="total">@foreach ($section->columns as $key => [$label, $type])<td @class(['r' => $right($type), 'n' => $type !== 'text'])>{{ isset($section->total[$key]) ? Section::format($section->total[$key], $type === 'date' ? 'text' : $type) : '' }}</td>@endforeach</tr>
                    @endif
                </tbody>
            </table>
            @endforeach
        @endif
    @endforeach
</body>
</html>
