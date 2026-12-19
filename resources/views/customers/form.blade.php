@php $editing = $customer->exists; $title = $editing ? 'Modifier le client' : 'Nouveau client'; @endphp
<x-layouts.app :title="$title">
    <x-page-header :title="$title" :back="$editing ? route('clients.show', $customer) : route('clients.index')" />
    <form method="POST" action="{{ $editing ? route('clients.update', $customer) : route('clients.store') }}"
          x-data="{ envoi: false }" @submit="envoi = true">
        @csrf
        @if ($editing) @method('PUT') @endif
        <fieldset class="rounded-field border border-slate-200 bg-white p-4 sm:p-5">
            <div class="grid gap-4 sm:grid-cols-2">
                <x-field name="name" label="Nom et prénoms" :value="$customer->name" required maxlength="120" autocomplete="off" />
                <x-field name="phone" label="Numéro de téléphone" type="tel" inputmode="tel" :value="$customer->phone" required
                         hint="10 chiffres, avec ou sans +225." />
                <x-field name="address" label="Adresse" :value="$customer->address" class="sm:col-span-2" maxlength="255" />
            </div>
        </fieldset>
        <div class="sticky bottom-16 mt-6 flex gap-3 border-t border-slate-200 bg-slate-50 py-3 lg:static lg:border-0 lg:bg-transparent">
            <button type="submit" class="btn-primary flex-1 sm:flex-none" :disabled="envoi">Enregistrer</button>
            <a href="{{ $editing ? route('clients.show', $customer) : route('clients.index') }}" class="btn-secondary">Annuler</a>
        </div>
    </form>
</x-layouts.app>
