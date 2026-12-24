<x-layouts.app title="Catalogue">
    <x-page-header title="Catalogue" subtitle="Commun à toutes les boutiques. Chaque boutique fixe ses propres prix." />

    <section>
        <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-base font-semibold text-slate-900">Modèles de téléphones et tablettes</h2>
            <a href="{{ route('modeles.create') }}" class="btn-primary"><x-icon name="plus" /><span>Nouveau modèle</span></a>
        </div>

        <nav class="mb-3 flex flex-wrap gap-2" aria-label="Filtrer par catégorie">
            <a href="{{ route('catalogue.index') }}" @class(['inline-flex h-11 items-center rounded-field px-4 text-sm font-medium ring-1 ring-inset', 'bg-primary text-white ring-primary' => ! $category, 'bg-white text-slate-700 ring-slate-300 hover:bg-slate-50' => $category]) @if (! $category) aria-current="true" @endif>Tous</a>
            @foreach (\App\Models\PhoneModel::CATEGORIES as $key => $label)
                <a href="{{ route('catalogue.index', ['categorie' => $key]) }}" @class(['inline-flex h-11 items-center rounded-field px-4 text-sm font-medium ring-1 ring-inset', 'bg-primary text-white ring-primary' => $category === $key, 'bg-white text-slate-700 ring-slate-300 hover:bg-slate-50' => $category !== $key]) @if ($category === $key) aria-current="true" @endif>{{ $label }}</a>
            @endforeach
        </nav>

        @if ($models->isEmpty())
            <div class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center">
                <p class="text-sm font-medium text-slate-900">Aucun modèle.</p>
                <p class="mt-1 text-sm text-slate-600">Ajoutez les modèles que vos boutiques vendent : marque, nom, catégorie.</p>
            </div>
        @else
            <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
                @foreach ($models as $m)
                    <li>
                        <a href="{{ route('modeles.edit', $m) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
                            <div class="min-w-0 flex-1">
                                <p @class(['text-sm font-medium', 'text-slate-900' => $m->is_active, 'text-slate-500' => ! $m->is_active])>{{ $m->label() }}</p>
                                <p class="mt-0.5 text-xs text-slate-500">{{ $m->categoryLabel() }}@unless ($m->is_active) · archivé @endunless</p>
                            </div>
                            <x-icon name="chevron-right" class="size-4 text-slate-400" />
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <section class="mt-8">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-base font-semibold text-slate-900">Accessoires</h2>
            <a href="{{ route('accessoires.create') }}" class="btn-secondary"><x-icon name="plus" /><span>Nouvel accessoire</span></a>
        </div>

        @if ($accessories->isEmpty())
            <div class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center">
                <p class="text-sm font-medium text-slate-900">Aucun accessoire.</p>
                <p class="mt-1 text-sm text-slate-600">Chargeurs, coques, écouteurs : chaque boutique en suit la quantité.</p>
            </div>
        @else
            <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
                @foreach ($accessories as $a)
                    <li>
                        <a href="{{ route('accessoires.edit', $a) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
                            <div class="min-w-0 flex-1">
                                <p @class(['text-sm font-medium', 'text-slate-900' => $a->is_active, 'text-slate-500' => ! $a->is_active])>{{ $a->name }}</p>
                                <p class="mt-0.5 text-xs text-slate-500">{{ $a->category ?? 'Sans catégorie' }}@unless ($a->is_active) · archivé @endunless</p>
                            </div>
                            <x-icon name="chevron-right" class="size-4 text-slate-400" />
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</x-layouts.app>
