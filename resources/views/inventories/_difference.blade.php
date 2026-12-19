{{-- Écart signé, avec le vrai signe moins. --}}
<span @class(['rounded px-2 py-0.5 text-xs font-semibold tabular', 'bg-red-100 text-red-800' => $value < 0, 'bg-amber-100 text-amber-900' => $value > 0])>{{ $value < 0 ? '−'.abs($value) : '+'.$value }}</span>
