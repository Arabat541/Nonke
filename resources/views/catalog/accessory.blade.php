@php $editing = $accessory->exists; @endphp
<x-layouts.app :title="$editing ? $accessory->name : 'Nouvel accessoire'">
    <x-page-header :title="$editing ? $accessory->name : 'Nouvel accessoire'" :back="route('catalogue.index')" />

    <form method="POST" action="{{ $editing ? route('accessoires.update', $accessory) : route('accessoires.store') }}"
          x-data="{ envoi: false }" @submit="envoi = true">
        @csrf
        @if ($editing) @method('PUT') @endif
        <div class="space-y-4 rounded-field border border-slate-200 bg-white p-4 sm:p-5">
            <div>
                <x-field name="name" label="Nom" :value="$accessory->name" required maxlength="120" autocomplete="off"
                         hint="Assez précis pour le reconnaître : Chargeur rapide 25 W USB-C." />
                @include('catalog._confirm_similar')
            </div>
            <x-field name="category" label="Catégorie" :value="$accessory->category" maxlength="60" list="categories" autocomplete="off" />
            <datalist id="categories">
                @foreach (\App\Models\Accessory::query()->whereNotNull('category')->distinct()->orderBy('category')->pluck('category') as $cat)
                    <option value="{{ $cat }}">
                @endforeach
            </datalist>
        </div>

        <div class="sticky bottom-16 mt-6 flex gap-3 border-t border-slate-200 bg-slate-50 py-3 lg:static lg:border-0 lg:bg-transparent">
            <button type="submit" class="btn-primary flex-1 sm:flex-none" :disabled="envoi">Enregistrer</button>
            <a href="{{ route('catalogue.index') }}" class="btn-secondary">Annuler</a>
        </div>
    </form>

    @if ($editing)
        @include('catalog._archive', ['item' => $accessory, 'archive' => route('accessoires.archive', $accessory), 'restore' => route('accessoires.restore', $accessory)])
    @endif
</x-layouts.app>
