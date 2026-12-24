<x-layouts.app title="Caisse">
    <x-page-header title="Caisse" subtitle="Tiroir et coffre de la boutique." />

    @if ($needsShop)
        @include('cash._needs-shop')
    @else
        @if ($open)
            <a href="{{ route('caisse.closings.show', $open) }}" class="mb-4 flex items-center justify-between gap-3 rounded-field border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 hover:bg-amber-100">
                <span>Comptage du {{ $open->counted_at->format('d/m/Y à H:i') }} : <strong>{{ $open->status->label() }}</strong></span>
                <x-icon name="chevron-right" class="size-4" />
            </a>
        @endif

        {{-- Actions selon les droits --}}
        <div class="mb-6 grid grid-cols-2 gap-3 sm:flex sm:flex-wrap">
            @if ($can['count'])
                <a href="{{ route('caisse.count') }}" class="btn-primary col-span-2">{{ $open ? 'Recompter la caisse' : 'Compter la caisse' }}</a>
            @endif
            @if ($can['review'])
                <a href="{{ route('caisse.review', $open) }}" class="btn-primary col-span-2">Vérifier le comptage</a>
            @endif
            @if ($can['close'])
                <a href="{{ route('caisse.closings.show', $open) }}" class="btn-primary col-span-2">Clôturer la caisse</a>
            @endif
            @if ($can['expense'])
                <a href="{{ route('caisse.expense') }}" class="btn-secondary px-3 text-sm sm:px-5 sm:text-base">Nouvelle dépense</a>
            @endif
            @if ($can['safeMove'])
                <a href="{{ route('caisse.safe-move') }}" class="btn-secondary px-3 text-sm sm:px-5 sm:text-base">Coffre → tiroir</a>
            @endif
            @if ($can['collect'])
                <a href="{{ route('caisse.collect') }}" class="btn-secondary px-3 text-sm sm:px-5 sm:text-base">Collecte du coffre</a>
            @endif
            @if ($can['adjust'])
                <a href="{{ route('caisse.adjust') }}" class="btn-secondary px-3 text-sm sm:px-5 sm:text-base">Ajustement</a>
            @endif
        </div>

        @if ($dueExpenses->isNotEmpty())
            <section class="mb-6" aria-label="Dépenses à approuver">
                <h2 class="mb-3 text-base font-semibold text-slate-900">Dépenses à approuver</h2>
                <ul class="divide-y divide-slate-100 rounded-field border border-amber-200 bg-amber-50 text-sm">
                    @foreach ($dueExpenses as $expense)
                        <li class="flex flex-wrap items-center gap-3 px-4 py-3">
                            <div class="min-w-0 flex-1">
                                <p class="font-medium text-slate-900">{{ $expense->label }}</p>
                                <p class="mt-0.5 text-xs text-slate-600">Échéance du {{ $expense->next_due_on->format('d/m/Y') }} · {{ fcfa($expense->planned_amount) }}</p>
                            </div>
                            <a href="{{ route('depenses.approve', $expense->id) }}" class="btn-secondary">Approuver</a>
                            @if (auth()->user()->isPatron())
                                <form method="POST" action="{{ route('depenses.skip', $expense->id) }}" class="flex w-full gap-2 sm:w-auto" x-data="{ sending: false }" @submit="sending = true">
                                    @csrf
                                    <input type="hidden" name="due_on" value="{{ $expense->next_due_on->toDateString() }}">
                                    <input name="note" maxlength="255" required placeholder="Note (ex. payé par le patron)" aria-label="Note pour ignorer l'échéance" class="field-input min-w-0 flex-1">
                                    <button type="submit" class="btn-secondary" :disabled="sending">Ignorer</button>
                                </form>
                            @endif
                        </li>
                    @endforeach
                </ul>
                @error('expense')<p class="field-error">{{ $message }}</p>@enderror
                @error('note')<p class="field-error">{{ $message }}</p>@enderror
            </section>
        @endif

        @if ($canSeeBalances)
            <section class="mb-6 grid gap-3 sm:grid-cols-2" aria-label="Soldes">
                @foreach ([['Solde du tiroir', $drawer], ['Solde du coffre', $safe]] as [$label, $balances])
                    <div class="rounded-field border border-slate-200 bg-white p-4">
                        <h2 class="text-sm font-semibold text-slate-900">{{ $label }}</h2>
                        <dl class="mt-2 divide-y divide-slate-100 text-sm">
                            @foreach (\App\Enums\CashBucket::cases() as $bucket)
                                @if ($bucket === \App\Enums\CashBucket::Especes || $balances[$bucket->value] !== 0)
                                    <div class="flex justify-between gap-3 py-1.5">
                                        <dt class="text-slate-600">{{ $bucket->label() }}</dt>
                                        <dd @class(['tabular font-medium', 'text-slate-900' => $balances[$bucket->value] >= 0, 'text-red-700' => $balances[$bucket->value] < 0])>{{ fcfa($balances[$bucket->value]) }}</dd>
                                    </div>
                                @endif
                            @endforeach
                            <div class="flex justify-between gap-3 py-1.5 font-semibold">
                                <dt class="text-slate-900">Total</dt>
                                <dd class="tabular text-slate-900">{{ fcfa(array_sum($balances)) }}</dd>
                            </div>
                        </dl>
                    </div>
                @endforeach
            </section>
        @endif

        <h2 class="mb-3 text-base font-semibold text-slate-900">Mouvements du tiroir depuis la dernière clôture</h2>
        @if ($movements->isEmpty())
            <div class="mb-6 rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center text-sm text-slate-600">Aucun mouvement pour l'instant.</div>
        @else
            @include('cash._movements', ['lines' => $movements, 'mark' => $open?->movement_mark])
            <div class="mt-4 mb-6">{{ $movements->links() }}</div>
        @endif

        @if ($canSeeSafe)
            <h2 class="mb-3 text-base font-semibold text-slate-900">Mouvements du coffre</h2>
            @if ($safeMovements->isEmpty())
                <div class="mb-6 rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center text-sm text-slate-600">Aucun mouvement dans le coffre.</div>
            @else
                @include('cash._movements', ['lines' => $safeMovements])
                <div class="mt-4 mb-6">{{ $safeMovements->links() }}</div>
            @endif
        @endif

        <h2 class="mb-3 text-base font-semibold text-slate-900">Dernières clôtures</h2>
        @if ($closings->isEmpty())
            <div class="mb-6 rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center text-sm text-slate-600">Aucune clôture pour l'instant.</div>
        @else
            <ul class="mb-6 divide-y divide-slate-100 rounded-field border border-slate-200 bg-white text-sm">
                @foreach ($closings as $closing)
                    @php $gap = array_sum($closing->differences ?? []); @endphp
                    <li>
                        <a href="{{ route('caisse.closings.show', $closing) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
                            <div class="min-w-0 flex-1">
                                <p class="font-medium text-slate-900">{{ $closing->counted_at->format('d/m/Y H:i') }} · {{ $closing->status->label() }}</p>
                                <p class="mt-0.5 text-xs text-slate-500">
                                    Compté par {{ $closing->counter?->name }}@if ($closing->verifier) · vérifié par {{ $closing->verifier->name }}@endif
                                </p>
                            </div>
                            @if ($canSeeBalances || $closing->status !== \App\Enums\CashClosingStatus::ARecompter)
                                <p @class(['text-xs tabular', 'text-slate-500' => $gap === 0, 'text-red-700' => $gap !== 0])>{{ $gap === 0 ? 'Sans écart' : 'Écart '.fcfa($gap) }}</p>
                            @endif
                            <x-icon name="chevron-right" class="size-4 text-slate-400" />
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($collections->isNotEmpty())
            <h2 class="mb-3 text-base font-semibold text-slate-900">Dernières collectes</h2>
            <ul class="mb-6 divide-y divide-slate-100 rounded-field border border-slate-200 bg-white text-sm">
                @foreach ($collections as $collection)
                    @php $gap = array_sum($collection->collected) - array_sum($collection->expected); @endphp
                    <li class="flex items-start gap-3 px-4 py-3">
                        <div class="min-w-0 flex-1">
                            <p class="font-medium text-slate-900">{{ $collection->created_at->format('d/m/Y H:i') }} · {{ $collection->user?->name }}</p>
                            @if ($collection->note)<p class="mt-0.5 text-xs text-slate-600">{{ $collection->note }}</p>@endif
                        </div>
                        <div class="text-right">
                            <p class="tabular font-medium text-slate-900">{{ fcfa(array_sum($collection->collected)) }}</p>
                            @if ($gap !== 0)<p class="text-xs tabular text-red-700">Écart {{ fcfa($gap) }}</p>@endif
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    @endif
</x-layouts.app>
