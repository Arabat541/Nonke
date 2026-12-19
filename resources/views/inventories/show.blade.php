<x-layouts.app :title="'Inventaire du '.$inventory->validated_at?->format('d/m/Y')">
    <x-page-header :title="$inventory->status === \App\Enums\InventoryStatus::Valide ? 'Inventaire du '.$inventory->validated_at->format('d/m/Y') : 'Inventaire annulé'"
                   :back="route('inventaires.index')" :subtitle="$inventory->shop->displayName()" />

    <dl class="mb-6 grid grid-cols-2 gap-3 rounded-field border border-slate-200 bg-white p-4 text-sm sm:grid-cols-3">
        <div><dt class="text-slate-500">Ouvert</dt><dd class="font-medium text-slate-900 tabular">{{ $inventory->created_at->format('d/m/Y H:i') }} · {{ $inventory->opener->name }}</dd></div>
        @if ($inventory->validated_at)
            <div><dt class="text-slate-500">Validé</dt><dd class="font-medium text-slate-900 tabular">{{ $inventory->validated_at->format('d/m/Y H:i') }} · {{ $inventory->validator->name }}</dd></div>
        @endif
        <div><dt class="text-slate-500">Conformes</dt><dd class="font-medium text-slate-900 tabular">{{ $okCount }}</dd></div>
        @if ($showCosts && $lines->isNotEmpty())
            <div><dt class="text-slate-500">Valeur des écarts</dt><dd class="font-semibold text-slate-900 tabular">{{ fcfa($lines->where('outcome', '!=', 'inconnu')->sum(fn ($l) => $l->difference * $l->unit_cost)) }}</dd></div>
        @endif
    </dl>

    @php $outcomes = ['ok' => 'Conforme', 'perdu' => 'Marqué perdu', 'retrouve' => 'Retrouvé, remis en stock', 'inconnu' => 'IMEI inconnu, sans effet',
        'ajuste' => 'Quantité ajustée', 'non_verifie' => "A bougé pendant l'inventaire, non vérifié", 'sorti' => 'Sans effet sur le stock']; @endphp
    <h2 class="mb-3 text-base font-semibold text-slate-900">Écarts</h2>
    @if ($lines->isEmpty())
        <div class="mb-6 rounded-field border border-dashed border-slate-300 bg-white px-4 py-6 text-center text-sm text-slate-600">Aucun écart.</div>
    @else
        <ul class="mb-6 divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
            @foreach ($lines as $line)
                <li class="flex items-center gap-3 px-4 py-3">
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm font-medium text-slate-900">{{ $line->label }}</p>
                        <p class="text-xs text-slate-500 tabular">
                            @if ($line->imei) IMEI {{ $line->imei }} · @endif{{ $outcomes[$line->outcome] }}
                            @if (in_array($line->outcome, ['ok', 'ajuste'], true)) · @include('inventories._counts', ['counted' => $line->counted, 'moved' => $line->moved, 'expected' => $line->expected]) @endif
                            @if ($line->reason) · {{ $line->reason }} @endif
                            @if ($showCosts && $line->outcome !== 'inconnu' && $line->unit_cost && $line->difference !== 0) · {{ fcfa(abs($line->difference) * $line->unit_cost) }} @endif
                        </p>
                    </div>
                    @include('inventories._difference', ['value' => $line->difference])
                </li>
            @endforeach
        </ul>
    @endif

    @if ($inventory->below_threshold)
        <h2 class="mb-3 text-base font-semibold text-slate-900">Sous le seuil d'alerte</h2>
        <ul class="divide-y divide-amber-100 rounded-field border border-amber-200 bg-amber-50">
            @foreach ($inventory->below_threshold as $row)
                <li class="flex items-center justify-between gap-3 px-4 py-2 text-sm text-amber-900">
                    <span>{{ $row['accessory'] }}</span>
                    <span class="tabular">{{ $row['quantity'] }} en stock · seuil {{ $row['threshold'] }}</span>
                </li>
            @endforeach
        </ul>
    @endif
</x-layouts.app>
