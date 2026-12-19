<x-layouts.app :title="'Réception '.$transfer->number">
    <x-page-header :title="'Réception '.$transfer->number" :back="route('transferts.show', $transfer)"
                   :subtitle="'Envoyé par '.$transfer->fromShop->displayName().' le '.$transfer->sent_at->format('d/m/Y à H:i')" />

    <form method="POST" action="{{ route('transferts.reception.store', $transfer) }}" x-data="{ envoi: false, extras: [] }" @submit="envoi = true">
        @csrf
        @error('transfer')<div role="alert" class="mb-4 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>@enderror
        @error('shop')<div role="alert" class="mb-4 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>@enderror

        <p class="mb-3 text-sm text-slate-600">Vérifiez chaque article du colis. Décochez un appareil absent, corrigez une quantité différente.</p>

        <ul class="mb-6 divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
            @foreach ($lines as $line)
                <li class="px-4 py-3">
                    @if ($line['device'])
                        <label class="flex min-h-12 cursor-pointer items-center gap-3">
                            <input type="checkbox" name="received_devices[]" value="{{ $line['id'] }}" class="size-6 rounded border-slate-300 text-primary"
                                   @checked(old() ? in_array($line['id'], old('received_devices', [])) : true)>
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-sm font-medium text-slate-900">{{ $line['label'] }}</span>
                                <span class="block text-xs text-slate-500 tabular">IMEI {{ $line['imei'] }}</span>
                            </span>
                            <span class="text-sm font-medium text-slate-700">Reçu</span>
                        </label>
                    @else
                        <div class="flex items-center gap-3">
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-medium text-slate-900">{{ $line['label'] }}</p>
                                <p class="text-xs text-slate-500 tabular">{{ $line['sent'] }} envoyé{{ $line['sent'] > 1 ? 's' : '' }}</p>
                            </div>
                            <div class="w-28">
                                <label for="received-{{ $line['id'] }}" class="sr-only">Quantité reçue</label>
                                <input id="received-{{ $line['id'] }}" name="received[{{ $line['id'] }}]" type="number" min="0" step="1" inputmode="numeric"
                                       class="field-input tabular" value="{{ old('received.'.$line['id'], $line['sent']) }}" required>
                            </div>
                        </div>
                        @error('received.'.$line['id'])<p class="field-error">{{ $message }}</p>@enderror
                    @endif
                </li>
            @endforeach
        </ul>

        <section class="mb-6">
            <h2 class="mb-2 text-base font-semibold text-slate-900">Appareil reçu en plus ?</h2>
            <p class="mb-3 text-sm text-slate-600">Notez son IMEI : le patron décidera. Il n'entre pas dans votre stock.</p>
            <template x-for="(value, i) in extras" :key="i">
                <div class="mb-2 flex gap-2">
                    <input :name="`extra_imeis[${i}]`" x-model="extras[i]" class="field-input tabular" inputmode="numeric" maxlength="20" autocomplete="off" aria-label="IMEI en trop">
                    <button type="button" class="btn-secondary shrink-0" @click="extras.splice(i, 1)">Retirer</button>
                </div>
            </template>
            <button type="button" class="btn-secondary w-full sm:w-auto" @click="extras.push('')"><x-icon name="plus" /> Ajouter un IMEI</button>
            @foreach ($errors->get('extra_imeis.*') as $messages)<p class="field-error">{{ $messages[0] }}</p>@endforeach
        </section>

        <div class="sticky bottom-16 flex gap-3 border-t border-slate-200 bg-slate-50 py-3 lg:static lg:border-0 lg:bg-transparent">
            <button class="btn-primary flex-1 sm:flex-none" :disabled="envoi">Confirmer la réception</button>
        </div>
    </form>
</x-layouts.app>
