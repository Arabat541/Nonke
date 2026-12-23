@props(['section', 'rows', 'bare' => false])
@php
    use App\Support\Reports\Section;
    $right = fn (string $type) => in_array($type, ['money', 'int', 'percent'], true);
    $first = array_key_first($section->columns);
@endphp
{{-- Tableau large : il défile dans son cadre, la première colonne reste visible. --}}
<div @class(['relative overflow-x-auto', 'rounded-field border border-slate-200 bg-white' => ! $bare]) tabindex="0" role="region" aria-label="{{ $section->title }}">
    <table class="w-full border-collapse text-sm">
        <thead>
            <tr class="border-b border-slate-200 text-slate-600">
                @foreach ($section->columns as $key => [$label, $type])
                    <th scope="col" @class(['px-3 py-2 align-bottom font-medium whitespace-nowrap', 'text-right' => $right($type), 'text-left' => ! $right($type), 'sticky left-0 bg-white' => $key === $first && count($section->columns) > 2])>{{ $label }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
            @foreach ($rows as $row)
                <tr>
                    @foreach ($section->columns as $key => [$label, $type])
                        @php $value = $row[$key] ?? null; $text = Section::format($value, $type); @endphp
                        <td @class(['px-3 py-2', 'tabular whitespace-nowrap' => $type !== 'text', 'text-right' => $right($type), 'text-red-700' => $right($type) && is_numeric($value) && $value < 0,
                            'sticky left-0 max-w-40 bg-white sm:max-w-none' => $key === $first && count($section->columns) > 2, 'min-w-28' => $type === 'text' && $key !== $first])>
                            @if ($key === $first && ($row['_url'] ?? null))<a href="{{ $row['_url'] }}" class="font-medium text-primary hover:underline">{{ $text }}</a>@else{{ $text }}@endif
                        </td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
        @if ($section->total)
            <tfoot>
                <tr class="border-t border-slate-300 font-semibold text-slate-900">
                    @foreach ($section->columns as $key => [$label, $type])
                        <td @class(['px-3 py-2', 'tabular whitespace-nowrap' => $type !== 'text', 'text-right' => $right($type), 'sticky left-0 bg-white' => $key === $first && count($section->columns) > 2])>{{ isset($section->total[$key]) ? Section::format($section->total[$key], $type === 'date' ? 'text' : $type) : '' }}</td>
                    @endforeach
                </tr>
            </tfoot>
        @endif
    </table>
</div>
