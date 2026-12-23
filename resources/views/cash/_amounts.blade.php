{{-- Calculé, compté et écart par poche d'une clôture. --}}
<div class="overflow-x-auto rounded-field border border-slate-200 bg-white">
    <table class="w-full text-sm">
        <thead class="bg-slate-50 text-left text-xs text-slate-500">
            <tr><th class="px-4 py-2 font-medium">Moyen</th><th class="px-4 py-2 text-right font-medium">Calculé</th><th class="px-4 py-2 text-right font-medium">Compté</th><th class="px-4 py-2 text-right font-medium">Écart</th></tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
            @forelse ($closing->counted ?? [] as $key => $counted)
                @php $gap = $closing->differences[$key] ?? 0; @endphp
                <tr>
                    <td class="px-4 py-2 text-slate-900">{{ \App\Enums\CashBucket::from($key)->label() }}</td>
                    <td class="px-4 py-2 text-right tabular text-slate-700">{{ fcfa($closing->expected[$key] ?? 0) }}</td>
                    <td class="px-4 py-2 text-right tabular font-medium text-slate-900">{{ fcfa($counted) }}</td>
                    <td @class(['px-4 py-2 text-right tabular', 'text-slate-500' => $gap === 0, 'font-medium text-red-700' => $gap !== 0])>{{ $gap === 0 ? '—' : fcfa($gap) }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="px-4 py-3 text-center text-slate-600">Tiroir vide : rien à compter.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
