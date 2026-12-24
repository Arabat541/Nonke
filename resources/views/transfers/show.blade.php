<x-layouts.app :title="'Transfert '.$transfer->number">
    @if (session('transfer_sent'))
        {{-- Transfert envoyé : le brouillon gardé dans le navigateur n'a plus lieu d'être. --}}
        <script>try { localStorage.removeItem('nonke.transfert.{{ auth()->id() }}'); } catch (e) {}</script>
    @endif

    <x-page-header :title="'Transfert '.$transfer->number" :back="route('transferts.index')"
                   :subtitle="$transfer->fromShop->displayName().' → '.$transfer->toShop->displayName()" />

    @if ($transfer->isAlert())
        <div role="alert" class="mb-4 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            Envoyé il y a {{ $transfer->sent_at->diffForHumans(null, true) }} et toujours pas reçu.
        </div>
    @endif

    <dl class="mb-6 grid grid-cols-2 gap-3 rounded-field border border-slate-200 bg-white p-4 text-sm sm:grid-cols-3">
        <div><dt class="text-slate-500">Statut</dt><dd class="mt-0.5"><x-transfers.status :transfer="$transfer" /></dd></div>
        <div><dt class="text-slate-500">Envoyé</dt><dd class="font-medium text-slate-900 tabular">{{ $transfer->sent_at->format('d/m/Y H:i') }} · {{ $transfer->sender->name }}</dd></div>
        @if ($transfer->received_at)
            <div><dt class="text-slate-500">Reçu</dt><dd class="font-medium text-slate-900 tabular">{{ $transfer->received_at->format('d/m/Y H:i') }} · {{ $transfer->receiver->name }}</dd></div>
        @endif
        @if ($transfer->cancelled_at)
            <div><dt class="text-slate-500">Annulé</dt><dd class="font-medium text-slate-900 tabular">{{ $transfer->cancelled_at->format('d/m/Y H:i') }} · {{ $transfer->canceller->name }}</dd></div>
        @endif
        @if ($transfer->settled_at)
            <div><dt class="text-slate-500">Réglé</dt><dd class="font-medium text-slate-900 tabular">{{ $transfer->settled_at->format('d/m/Y H:i') }} · {{ $transfer->settler->name }}</dd></div>
        @endif
        @if ($transfer->note)
            <div class="col-span-2 sm:col-span-3"><dt class="text-slate-500">Note d'envoi</dt><dd class="text-slate-900">{{ $transfer->note }}</dd></div>
        @endif
        @if ($transfer->cancel_reason)
            <div class="col-span-2 sm:col-span-3"><dt class="text-slate-500">Motif d'annulation</dt><dd class="text-slate-900">{{ $transfer->cancel_reason }}</dd></div>
        @endif
        @if ($transfer->settlement_note)
            <div class="col-span-2 sm:col-span-3"><dt class="text-slate-500">Note du patron</dt><dd class="text-slate-900">{{ $transfer->settlement_note }}</dd></div>
        @endif
    </dl>

    @php $resolutions = ['perdu' => 'Déclaré perdu', 'retour' => 'Rendu à l\'envoi', 'retire_envoi' => 'Retiré du stock d\'envoi', 'garde' => 'Gardé']; @endphp
    <h2 class="mb-3 text-base font-semibold text-slate-900">Articles</h2>
    <ul class="mb-6 divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
        @foreach ($lines as $line)
            <li class="flex items-center gap-3 px-4 py-3">
                <div class="min-w-0 flex-1">
                    <p class="text-sm font-medium text-slate-900">
                        @if ($line['url'])<a href="{{ $line['url'] }}" class="tap underline decoration-slate-300">{{ $line['label'] }}</a>@else{{ $line['label'] }}@endif
                    </p>
                    <p class="mt-0.5 text-xs text-slate-500 tabular">
                        @if ($line['device']) IMEI {{ $line['imei'] }} @else {{ $line['sent'] }} envoyé{{ $line['sent'] > 1 ? 's' : '' }} @endif
                        @if ($line['received'] !== null)
                            · @if ($line['device']) {{ $line['received'] ? 'reçu' : 'manquant' }} @else {{ $line['received'] }} reçu{{ $line['received'] > 1 ? 's' : '' }} @endif
                        @endif
                        @if ($line['resolution']) · {{ $resolutions[$line['resolution']] }} @endif
                    </p>
                </div>
                @if ($line['difference'])
                    <span class="rounded bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-900 tabular">{{ $line['difference'] > 0 ? '+' : '' }}{{ $line['difference'] }}</span>
                @endif
                @if ($line['device'])
                    <span class="text-sm tabular text-slate-900">{{ $line['sale_price'] !== null ? fcfa($line['sale_price']) : 'Sans prix' }}</span>
                @endif
            </li>
        @endforeach
    </ul>

    @if ($transfer->extras->isNotEmpty())
        <h2 class="mb-3 text-base font-semibold text-slate-900">IMEI reçus en trop</h2>
        <ul class="mb-6 divide-y divide-slate-100 rounded-field border border-amber-200 bg-amber-50 text-sm tabular text-amber-900">
            @foreach ($transfer->extras as $extra)
                <li class="px-4 py-2">{{ $extra->imei }}</li>
            @endforeach
        </ul>
    @endif

    <div class="flex flex-col gap-3 sm:flex-row">
        @if (\App\Actions\Stock\ReceiveTransfer::allowed(auth()->user(), $transfer))
            <a href="{{ route('transferts.reception.create', $transfer) }}" class="btn-primary">Recevoir</a>
        @endif
        @if (\App\Actions\Stock\SettleTransfer::allowed(auth()->user(), $transfer))
            <a href="{{ route('transferts.reglement.create', $transfer) }}" class="btn-primary">Régler l'écart</a>
        @endif
        @if (\App\Actions\Stock\CancelTransfer::allowed(auth()->user(), $transfer))
            <form method="POST" action="{{ route('transferts.cancel', $transfer) }}" x-data="{ open: false, envoi: false }" @submit="envoi = true" class="w-full sm:w-auto">
                @csrf @method('PATCH')
                <button type="button" class="btn-secondary w-full" x-show="!open" @click="open = true">Annuler le transfert</button>
                <div x-show="open" x-cloak class="rounded-field border border-slate-200 bg-white p-4">
                    <x-field name="reason" label="Motif" />
                    <button class="btn-danger mt-3 w-full sm:w-auto" :disabled="envoi">Confirmer l'annulation</button>
                </div>
            </form>
        @endif
    </div>
</x-layouts.app>
