<x-layouts.app :title="$shop->displayName()">
    <x-page-header :title="$shop->displayName()" :back="route('boutiques.index')"
                   :subtitle="$shop->is_active ? null : 'Boutique archivée : ses comptes ne peuvent pas se connecter.'" />
    <form method="POST" action="{{ route('boutiques.update', $shop) }}" enctype="multipart/form-data"
          x-data="{ envoi: false }" @submit="envoi = true">
        @method('PUT')
        @include('shops._form')
    </form>

    <section class="mt-8 rounded-field border border-slate-200 bg-white p-4 sm:p-5">
        <div class="flex items-center justify-between gap-3">
            <h2 class="text-sm font-semibold text-slate-900">Dépenses récurrentes</h2>
            <a href="{{ route('boutiques.depenses.create', $shop) }}" class="btn-secondary">Ajouter</a>
        </div>
        @if ($expenses->isEmpty())
            <p class="mt-2 text-sm text-slate-600">Aucune dépense prévue (loyer, électricité…).</p>
        @else
            <ul class="mt-2 divide-y divide-slate-100 text-sm">
                @foreach ($expenses as $expense)
                    <li>
                        <a href="{{ route('boutiques.depenses.edit', [$shop, $expense->id]) }}" class="flex items-center gap-3 py-3 hover:bg-slate-50">
                            <div class="min-w-0 flex-1">
                                <p class="font-medium text-slate-900">{{ $expense->label }}@unless ($expense->active) <span class="text-xs font-normal text-slate-500">(désactivée)</span>@endunless</p>
                                <p class="mt-0.5 text-xs text-slate-500">{{ $expense->rhythm->label() }} · prochaine échéance le {{ $expense->next_due_on->format('d/m/Y') }}@unless ($expense->approvable_by_manager) · patron seul @endunless</p>
                            </div>
                            <p class="tabular font-medium text-slate-900">{{ fcfa($expense->planned_amount) }}</p>
                            <x-icon name="chevron-right" class="size-4 text-slate-400" />
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <section class="mt-8 rounded-field border border-slate-200 bg-white p-4 sm:p-5">
        @if ($shop->is_active)
            <h2 class="text-sm font-semibold text-slate-900">Archiver la boutique</h2>
            <p class="mt-1 text-sm text-slate-600">La boutique disparaît du sélecteur et ses comptes ne peuvent plus se connecter. Son historique est conservé ; vous pourrez la réactiver.</p>
            <form method="POST" action="{{ route('boutiques.archive', $shop) }}" class="mt-3"
                  onsubmit="return confirm('Archiver {{ addslashes($shop->displayName()) }} ?')">
                @csrf @method('PATCH')
                <button class="btn-danger">Archiver</button>
            </form>
        @else
            <h2 class="text-sm font-semibold text-slate-900">Réactiver la boutique</h2>
            <form method="POST" action="{{ route('boutiques.restore', $shop) }}" class="mt-3">
                @csrf @method('PATCH')
                <button class="btn-secondary">Réactiver</button>
            </form>
        @endif
    </section>
</x-layouts.app>
