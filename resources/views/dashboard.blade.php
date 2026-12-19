<x-layouts.app title="Accueil">
    <h1 class="text-xl font-semibold text-slate-900">Accueil</h1>
    <p class="mt-1 text-sm text-slate-600">{{ $user->name }} · {{ config('nonke_permissions.roles.'.$user->roleName()) }}</p>

    @if ($shop)
        <section class="mt-5 rounded-field border border-slate-200 bg-white">
            <div class="border-b border-slate-200 px-4 py-3">
                <h2 class="text-sm font-semibold text-slate-900">{{ $shop->displayName() }}</h2>
            </div>
            <dl class="divide-y divide-slate-100 text-sm">
                <div class="flex gap-3 px-4 py-3">
                    <dt class="flex w-24 shrink-0 items-center gap-2 text-slate-500"><x-icon name="map-pin" class="size-4" />Adresse</dt>
                    <dd class="text-slate-900">{{ $shop->address ?: 'Non renseignée' }}</dd>
                </div>
                <div class="flex gap-3 px-4 py-3">
                    <dt class="flex w-24 shrink-0 items-center gap-2 text-slate-500"><x-icon name="phone" class="size-4" />Numéros</dt>
                    <dd class="tabular text-slate-900">{{ collect([$shop->phone_1, $shop->phone_2])->filter()->map(fn ($n) => \App\Support\Phone::format($n))->implode(' · ') ?: 'Non renseignés' }}</dd>
                </div>
            </dl>
        </section>
    @elseif ($user->isPatron())
        <section class="mt-5">
            <div class="flex items-end justify-between gap-3">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-slate-500">Boutiques</h2>
                @if (Route::has('boutiques.create'))
                    <a href="{{ route('boutiques.create') }}" class="text-sm font-semibold text-primary hover:underline">Ajouter</a>
                @endif
            </div>

            @if ($shops->isEmpty())
                <div class="mt-3 rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center">
                    <p class="text-sm font-medium text-slate-900">Aucune boutique pour l'instant.</p>
                    <p class="mt-1 text-sm text-slate-600">Commencez par créer la boutique d'Abengourou.</p>
                    @if (Route::has('boutiques.create'))
                        <a href="{{ route('boutiques.create') }}" class="btn-primary mt-4"><x-icon name="plus" />Créer une boutique</a>
                    @endif
                </div>
            @else
                <ul class="mt-3 divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
                    @foreach ($shops as $s)
                        <li class="flex items-center justify-between gap-3 px-4 py-3">
                            <div class="min-w-0">
                                <p class="truncate text-sm font-medium text-slate-900">{{ $s->displayName() }}</p>
                                <p class="text-xs text-slate-500">Reçus {{ $s->receipt_prefix }} · {{ $s->staff_count }} {{ Str::plural('compte', $s->staff_count) }}</p>
                            </div>
                            <form method="POST" action="{{ route('shop-context.update') }}">
                                @csrf
                                <input type="hidden" name="shop_id" value="{{ $s->id }}">
                                <button class="flex h-10 cursor-pointer items-center gap-1 rounded-field px-3 text-sm font-medium text-primary hover:bg-primary-light">
                                    Consulter<x-icon name="chevron-right" class="size-4" />
                                </button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @endif
</x-layouts.app>
