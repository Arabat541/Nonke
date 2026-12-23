<x-layouts.app title="Inventaires">
    <x-page-header title="Inventaires" subtitle="Comparer le stock de l'app au stock compté dans la boutique." />

    @error('shop')<div role="alert" class="mb-4 rounded-field border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>@enderror

    @if ($open->isNotEmpty())
        <section class="mb-6 space-y-3">
            @foreach ($open as $inventory)
                <div class="flex flex-wrap items-center justify-between gap-3 rounded-field border border-blue-200 bg-blue-50 px-4 py-3">
                    <p class="text-sm text-blue-900">Inventaire en cours · {{ $inventory->shop->displayName() }} · ouvert le {{ $inventory->created_at->format('d/m/Y à H:i') }}</p>
                    <a href="{{ route('inventaires.count', $inventory) }}" class="btn-primary">Reprendre le comptage</a>
                </div>
            @endforeach
        </section>
    @endif

    @if ($open->isEmpty() || $needsShop)
        <form method="POST" action="{{ route('inventaires.store') }}" class="mb-6 rounded-field border border-slate-200 bg-white p-4" x-data="{ envoi: false }" @submit="envoi = true">
            @csrf
            <p class="mb-3 text-sm text-slate-600">Pendant l'inventaire, la boutique ne peut ni envoyer ni recevoir de transfert, ni enregistrer de facture fournisseur.</p>
            @if ($needsShop)
                <label for="f-shop" class="field-label">Boutique</label>
                <select id="f-shop" name="shop_id" class="field-input mb-3" required>
                    <option value="">Choisir…</option>
                    @foreach ($shops as $shop)<option value="{{ $shop->id }}" @selected(old('shop_id') == $shop->id)>{{ $shop->displayName() }}</option>@endforeach
                </select>
                @error('shop_id')<p class="field-error mb-3">{{ $message }}</p>@enderror
            @endif
            <button class="btn-primary w-full sm:w-auto" :disabled="envoi"><x-icon name="plus" /> Nouvel inventaire</button>
        </form>
    @endif

    <h2 class="mb-3 text-base font-semibold text-slate-900">Inventaires validés</h2>
    @if ($done->isEmpty())
        <div class="rounded-field border border-dashed border-slate-300 bg-white px-4 py-8 text-center text-sm text-slate-600">Aucun inventaire validé pour l'instant.</div>
    @else
        <ul class="divide-y divide-slate-100 rounded-field border border-slate-200 bg-white">
            @foreach ($done as $inventory)
                <li>
                    <a href="{{ route('inventaires.show', $inventory) }}" class="flex items-center gap-3 px-4 py-3 hover:bg-slate-50">
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium text-slate-900">{{ $inventory->shop->displayName() }}</p>
                            <p class="mt-0.5 text-xs text-slate-500">Validé le {{ $inventory->validated_at->format('d/m/Y à H:i') }} par {{ $inventory->validator->name }}</p>
                        </div>
                        <span @class(['rounded px-2 py-0.5 text-xs font-semibold', 'bg-amber-100 text-amber-900' => $inventory->gaps_count, 'bg-green-100 text-green-800' => ! $inventory->gaps_count])>
                            {{ $inventory->gaps_count ? $inventory->gaps_count.' écart'.($inventory->gaps_count > 1 ? 's' : '') : 'Aucun écart' }}
                        </span>
                        <x-icon name="chevron-right" class="size-4 text-slate-400" />
                    </a>
                </li>
            @endforeach
        </ul>
        <div class="mt-4">{{ $done->links() }}</div>
    @endif
</x-layouts.app>
