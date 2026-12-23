<x-layouts.app title="Écarts de l'inventaire">
    <x-page-header title="Écarts de l'inventaire" :back="route('inventaires.count', $inventory)"
                   :subtitle="$inventory->shop->displayName().' · comparé au stock de maintenant'" />

    <form method="POST" action="{{ route('inventaires.validate', $inventory) }}" x-data="{ envoi: false }" @submit="envoi = true">
        @csrf
        @foreach ($errors->getMessages() as $key => $messages)
            @if (str_starts_with($key, 'counts.'))<div role="alert" class="mb-4 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $messages[0] }}</div>@endif
        @endforeach
        @error('inventory')<div role="alert" class="mb-4 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>@enderror

        <p class="mb-4 text-sm text-slate-600">{{ $okCount }} article{{ $okCount > 1 ? 's' : '' }} conforme{{ $okCount > 1 ? 's' : '' }}.
            {{ $lines->isEmpty() ? 'Aucun écart : la validation confirme le stock.' : 'Vérifiez les écarts ci-dessous avant de valider.' }}</p>

        @if ($lines->isNotEmpty())
            <ul class="mb-6 divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
                @foreach ($lines as $line)
                    <li class="px-4 py-3">
                        <div class="flex items-center gap-3">
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-medium text-slate-900">@if (isset($line['return_id']) && auth()->user()->can('fournisseurs.retourner'))<a href="{{ route('retours-fournisseur.show', $line['return_id']) }}" class="text-primary hover:underline">{{ $line['label'] }}</a>@else{{ $line['label'] }}@endif</p>
                                <p class="text-xs text-slate-500 tabular">
                                    @if ($line['imei']) IMEI {{ $line['imei'] }} · @endif
                                    @switch($line['outcome'])
                                        @case('perdu') non lu : sera marqué perdu @break
                                        @case('retrouve') déclaré perdu, lu : sera remis en stock @break
                                        @case('non_verifie') A bougé pendant l'inventaire, non vérifié : aucun effet sur le stock @break
                                        @case('a_recompter')
                                            <span class="font-medium text-red-700">Comptage inférieur aux ventes faites depuis : recomptez cet article</span> ·
                                            @include('inventories._counts', ['counted' => $line['counted'], 'moved' => $line['moved'], 'expected' => $line['expected']])
                                        @break
                                        @case('sorti')
                                        @case('inconnu') aucun effet sur le stock @break
                                        @default @include('inventories._counts', ['counted' => $line['counted'], 'moved' => $line['moved'], 'expected' => $line['expected']])
                                    @endswitch
                                </p>
                                @if (! empty($line['reserved']))
                                    <p class="text-xs text-slate-500">dont {{ collect($line['reserved'])->sum('quantity') }} réservé{{ collect($line['reserved'])->sum('quantity') > 1 ? 's' : '' }} :
                                        {{ collect($line['reserved'])->map(fn ($r) => mb_strtolower(mb_substr($r['number'], 0, 1)).mb_substr($r['number'], 1))->join(', ') }}</p>
                                @endif
                            </div>
                            @include('inventories._difference', ['value' => $line['difference']])
                        </div>
                        @if ($line['outcome'] === 'a_recompter')
                            <div class="mt-2 flex gap-2">
                                <label for="recount-{{ $line['accessory_id'] }}" class="sr-only">Nouvelle quantité comptée</label>
                                <input id="recount-{{ $line['accessory_id'] }}" form="recount-form-{{ $line['accessory_id'] }}" name="counted" type="number" min="0" step="1"
                                       inputmode="numeric" class="field-input w-24 tabular" required>
                                <button form="recount-form-{{ $line['accessory_id'] }}" class="btn-secondary shrink-0">Recompter</button>
                            </div>
                        @endif
                        @if ($line['outcome'] === 'ajuste')
                            @php $key = 'reasons.'.$line['accessory_id']; @endphp
                            <div class="mt-2">
                                <label for="reason-{{ $line['accessory_id'] }}" class="sr-only">Motif de l'écart</label>
                                <input id="reason-{{ $line['accessory_id'] }}" name="reasons[{{ $line['accessory_id'] }}]" class="field-input" list="motifs"
                                       value="{{ old($key, $line['reason']) }}" maxlength="255" placeholder="Motif (obligatoire)" required>
                                @error($key)<p class="field-error">{{ $message }}</p>@enderror
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
            <datalist id="motifs">
                <option value="Casse"><option value="Vol"><option value="Erreur de saisie"><option value="Facture fournisseur oubliée">
            </datalist>
        @endif

        <div class="flex flex-col gap-3 sm:flex-row">
            <button class="btn-primary" :disabled="envoi">Valider l'inventaire</button>
            <a href="{{ route('inventaires.count', $inventory) }}" class="btn-secondary">Reprendre le comptage</a>
        </div>
    </form>

    @foreach ($lines->where('outcome', 'a_recompter') as $line)
        <form id="recount-form-{{ $line['accessory_id'] }}" method="POST" action="{{ route('inventaires.counts', $inventory) }}">
            @csrf
            <input type="hidden" name="accessory_id" value="{{ $line['accessory_id'] }}">
            <input type="hidden" name="reason" value="{{ $line['reason'] }}">
            <input type="hidden" name="recount" value="1">
        </form>
    @endforeach
</x-layouts.app>
