@php $editing = $model->exists; @endphp
<x-layouts.app :title="$editing ? $model->label() : 'Nouveau modèle'">
    <x-page-header :title="$editing ? $model->label() : 'Nouveau modèle'" :back="route('catalogue.index')" />

    <form method="POST" action="{{ $editing ? route('modeles.update', $model) : route('modeles.store') }}"
          x-data="{ envoi: false }" @submit="envoi = true">
        @csrf
        @if ($editing) @method('PUT') @endif
        <div class="space-y-4 rounded-field border border-slate-200 bg-white p-4 sm:p-5">
            <x-field name="brand" label="Marque" :value="$model->brand" required maxlength="60" list="marques" autocomplete="off"
                     hint="Samsung, Tecno, Apple, Infinix…" />
            <datalist id="marques">
                @foreach (\App\Models\PhoneModel::query()->distinct()->orderBy('brand')->pluck('brand') as $brand)
                    <option value="{{ $brand }}">
                @endforeach
            </datalist>
            <div>
                <x-field name="name" label="Modèle" :value="$model->name" required maxlength="100" autocomplete="off"
                         hint="Le nom commercial, sans la marque : Galaxy A15, Spark 20…" />
                @include('catalog._confirm_similar')
            </div>
            <div>
                <label for="f-category" class="field-label">Catégorie</label>
                <select id="f-category" name="category" class="field-input">
                    @foreach (\App\Models\PhoneModel::CATEGORIES as $key => $label)
                        <option value="{{ $key }}" @selected(old('category', $model->category) === $key)>{{ $label }}</option>
                    @endforeach
                </select>
                @error('category')<p class="field-error">{{ $message }}</p>@enderror
            </div>
        </div>

        <div class="sticky bottom-16 mt-6 flex gap-3 border-t border-slate-200 bg-slate-50 py-3 lg:static lg:border-0 lg:bg-transparent">
            <button type="submit" class="btn-primary flex-1 sm:flex-none" :disabled="envoi">Enregistrer</button>
            <a href="{{ route('catalogue.index') }}" class="btn-secondary">Annuler</a>
        </div>
    </form>

    @if ($editing)
        @include('catalog._archive', ['item' => $model, 'archive' => route('modeles.archive', $model), 'restore' => route('modeles.restore', $model)])
    @endif
</x-layouts.app>
