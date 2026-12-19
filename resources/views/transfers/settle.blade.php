<x-layouts.app :title="'Régler '.$transfer->number">
    <x-page-header :title="'Régler l\'écart '.$transfer->number" :back="route('transferts.show', $transfer)"
                   :subtitle="$transfer->fromShop->displayName().' → '.$transfer->toShop->displayName()" />

    <form method="POST" action="{{ route('transferts.reglement.store', $transfer) }}" x-data="{ envoi: false }" @submit="envoi = true">
        @csrf
        @error('transfer')<div role="alert" class="mb-4 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>@enderror

        <ul class="mb-6 space-y-3">
            @foreach ($lines as $line)
                @php
                    $missing = $line['difference'] < 0;
                    $choices = $missing
                        ? ['perdu' => 'Perdu', 'retour' => 'Rendu à '.$transfer->fromShop->displayName()]
                        : ['retire_envoi' => 'Retirer du stock de '.$transfer->fromShop->displayName(), 'garde' => 'Ne rien retirer'];
                @endphp
                <li class="rounded-field border border-slate-200 bg-white p-4">
                    <p class="text-sm font-medium text-slate-900">{{ $line['label'] }}</p>
                    <p class="mb-3 text-xs text-slate-500 tabular">
                        @if ($line['device']) IMEI {{ $line['imei'] }} · manquant
                        @else {{ $line['sent'] }} envoyé{{ $line['sent'] > 1 ? 's' : '' }}, {{ $line['received'] }} reçu{{ $line['received'] > 1 ? 's' : '' }}
                            · {{ abs($line['difference']) }} {{ $missing ? 'manquant' : 'en trop' }}{{ abs($line['difference']) > 1 ? 's' : '' }}
                        @endif
                    </p>
                    <div class="grid gap-2 sm:grid-cols-2">
                        @foreach ($choices as $value => $label)
                            <label class="flex min-h-12 cursor-pointer items-center gap-3 rounded-field border border-slate-300 px-3 text-sm has-[:checked]:border-primary has-[:checked]:bg-primary-light">
                                <input type="radio" name="resolutions[{{ $line['id'] }}]" value="{{ $value }}" @checked(old('resolutions.'.$line['id']) === $value) required>
                                {{ $label }}
                            </label>
                        @endforeach
                    </div>
                    @error('resolutions.'.$line['id'])<p class="field-error">{{ $message }}</p>@enderror
                </li>
            @endforeach
        </ul>

        @if ($transfer->extras->isNotEmpty())
            <p class="mb-4 rounded-field border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                IMEI reçus en trop : {{ $transfer->extras->pluck('imei')->implode(', ') }}. Ils ne sont pas entrés en stock : mentionnez-les dans la note.
            </p>
        @endif

        <x-field name="note" label="Note du règlement" required />

        <button class="btn-primary mt-4 w-full sm:w-auto" :disabled="envoi">Clôturer le transfert</button>
    </form>
</x-layouts.app>
