<x-layouts.app :title="'Retour '.$return->number">
    @if (session('return_sent'))
        {{-- Retour envoyé : le brouillon gardé dans le navigateur n'a plus lieu d'être. --}}
        <script>try { localStorage.removeItem('nonke.retour.{{ auth()->id() }}'); } catch (e) {}</script>
    @endif

    <x-page-header :title="'Retour '.$return->number" :back="route('retours-fournisseur.index')" :subtitle="$return->supplier->name" />

    @if ($return->isAlert())
        <div role="alert" class="mb-4 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            Envoyé il y a {{ $return->sent_at->diffForHumans(null, true) }} et toujours sans réponse complète.
        </div>
    @endif

    <dl class="mb-6 grid grid-cols-2 gap-3 rounded-field border border-slate-200 bg-white p-4 text-sm sm:grid-cols-3">
        <div><dt class="text-slate-500">Statut</dt><dd class="mt-0.5"><x-supplier-returns.status :return="$return" /></dd></div>
        <div><dt class="text-slate-500">Envoyé</dt><dd class="font-medium text-slate-900 tabular">{{ $return->sent_at->format('d/m/Y H:i') }} · {{ $return->sender->name }}</dd></div>
        @if ($return->closed_at)
            <div><dt class="text-slate-500">Clos</dt><dd class="font-medium text-slate-900 tabular">{{ $return->closed_at->format('d/m/Y H:i') }} · {{ $return->closer->name }}</dd></div>
        @endif
        @if ($return->cancelled_at)
            <div><dt class="text-slate-500">Annulé</dt><dd class="font-medium text-slate-900 tabular">{{ $return->cancelled_at->format('d/m/Y H:i') }} · {{ $return->canceller->name }}</dd></div>
        @endif
        @if ($showShop)
            <div><dt class="text-slate-500">Boutique qui renvoie</dt><dd class="font-medium text-slate-900">{{ $return->shop->displayName() }}</dd></div>
        @endif
        @if ($creditTotal > 0)
            <div><dt class="text-slate-500">Avoirs accordés</dt><dd class="font-semibold text-slate-900 tabular">{{ fcfa($creditTotal) }}</dd></div>
        @endif
        <div class="col-span-2 sm:col-span-3"><dt class="text-slate-500">Motif</dt><dd class="break-words text-slate-900">{{ $return->reason }}</dd></div>
        <div class="col-span-2 sm:col-span-3"><a href="{{ route('fournisseurs.show', $return->supplier_id) }}" class="font-semibold text-primary hover:underline">Voir le fournisseur</a></div>
    </dl>

    <h2 class="mb-3 text-base font-semibold text-slate-900">Articles</h2>
    <ul class="mb-6 space-y-3">
        @foreach ($lines as $line)
            <li class="rounded-field border border-slate-200 bg-white p-4">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="text-sm font-medium text-slate-900">@if ($line['url'])<a href="{{ $line['url'] }}" class="hover:underline">{{ $line['label'] }}</a>@else{{ $line['label'] }}@endif</p>
                        <p class="mt-0.5 text-xs text-slate-500 tabular">
                            @if ($line['device']) IMEI {{ $line['imei'] }} @else {{ $line['quantity'] }} pièce{{ $line['quantity'] > 1 ? 's' : '' }} @endif
                            @if ($line['unit_cost'] !== null) · achat {{ fcfa($line['unit_cost']) }}@if (! $line['device']) l'unité @endif @endif
                        </p>
                        @if ($line['invoice'])
                            <p class="mt-0.5 text-xs text-slate-500">Facture @if ($line['invoice']['url'])<a href="{{ $line['invoice']['url'] }}" class="font-medium text-primary hover:underline">{{ $line['invoice']['label'] }}</a>@else{{ $line['invoice']['label'] }}@endif @if ($line['invoice']['shop'])· achetée par {{ $line['invoice']['shop'] }}@endif</p>
                        @endif
                    </div>
                    @if ($line['outcome'])
                        <span @class(['shrink-0 rounded px-2 py-0.5 text-xs font-semibold', $line['outcome'] === \App\Enums\SupplierReturnOutcome::Refuse ? 'bg-slate-100 text-slate-700' : 'bg-green-100 text-green-800'])>{{ $line['outcome']->label() }}</span>
                    @elseif ($line['pending'])
                        <span class="shrink-0 rounded bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-900">En attente</span>
                    @endif
                </div>

                @if ($line['error'])
                    <div role="alert" class="mt-3 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $line['error'] }} Votre saisie n'a pas été enregistrée.</div>
                @endif

                @if ($line['outcome'])
                    <div class="mt-3 space-y-1 border-t border-slate-100 pt-3 text-sm text-slate-700">
                        @if ($line['credit'] !== null)<p>Avoir de <span class="font-medium text-slate-900 tabular">{{ fcfa($line['credit']) }}</span></p>@endif
                        @if ($line['fee'])<p>Frais de réparation : <span class="font-medium text-slate-900 tabular">{{ fcfa($line['fee']) }}</span></p>@endif
                        @if ($line['replacement'])
                            <p class="tabular">Reçu à la place : @if ($line['replacement']['url'])<a href="{{ $line['replacement']['url'] }}" class="font-medium text-primary hover:underline">IMEI {{ $line['replacement']['imei'] }}</a>@else IMEI {{ $line['replacement']['imei'] }}@endif</p>
                        @endif
                        @if ($line['outcome'] === \App\Enums\SupplierReturnOutcome::Refuse && ! $line['device'])<p>{{ $line['scrapped'] ? 'Pièces jetées' : 'Pièces remises en stock' }}</p>@endif
                        @if ($line['note'])<p class="break-words">{{ $line['note'] }}</p>@endif
                        <p class="text-xs text-slate-500 tabular">{{ $line['resolved'] }}</p>
                    </div>
                @elseif ($line['form'])
                    @include('supplier-returns._answer')
                @elseif ($line['pending'])
                    <p class="mt-3 border-t border-slate-100 pt-3 text-sm text-slate-600">Le patron notera la réponse pour cet article.</p>
                @endif
            </li>
        @endforeach
    </ul>

    @if ($canCancel)
        <details class="rounded-field border border-slate-200 bg-white p-4">
            <summary class="cursor-pointer text-sm font-semibold text-red-700">Annuler le retour</summary>
            <form method="POST" action="{{ route('retours-fournisseur.cancel', $return) }}" class="mt-4" x-data="{ sending: false }" @submit="sending = true">
                @csrf @method('PATCH')
                <p class="text-sm text-slate-600">Envoyé par erreur ? Chaque article retrouve sa place et son statut d'avant.</p>
                <button type="submit" class="btn-danger mt-3 w-full sm:w-auto" :disabled="sending">Confirmer l'annulation</button>
            </form>
        </details>
    @endif
</x-layouts.app>
