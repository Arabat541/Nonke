@php
    $editing = $supplier->exists;
    $title = $editing ? 'Modifier le fournisseur' : 'Nouveau fournisseur';
    $back = $editing ? route('fournisseurs.show', $supplier) : route('fournisseurs.index');
@endphp
<x-layouts.app :title="$title">
    <x-page-header :title="$title" :back="$back" />
    <form method="POST" action="{{ $editing ? route('fournisseurs.update', $supplier) : route('fournisseurs.store') }}"
          x-data="{ envoi: false }" @submit="envoi = true">
        @csrf
        @if ($editing) @method('PUT') @endif
        <fieldset class="rounded-field border border-slate-200 bg-white p-4 sm:p-5">
            <div class="grid gap-4 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <x-field name="name" label="Nom" :value="$supplier->name" required maxlength="120" autocomplete="off" />
                    @include('catalog._confirm_similar')
                </div>
                <x-field name="contact_name" label="Personne à contacter" :value="$supplier->contact_name" maxlength="120" autocomplete="off" />
                <x-field name="city" label="Ville" :value="$supplier->city" maxlength="80" />
                <x-field name="phone" label="Téléphone" type="tel" inputmode="tel" :value="$supplier->phone"
                         hint="10 chiffres, avec ou sans +225." />
                <x-field name="phone2" label="Second téléphone" type="tel" inputmode="tel" :value="$supplier->phone2" />
                <x-field name="address" label="Adresse" :value="$supplier->address" class="sm:col-span-2" maxlength="255" />
                <x-number-field name="payment_terms_days" label="Délai de paiement habituel" unit="jours" max="365"
                                :value="$supplier->payment_terms_days" hint="0 : paiement comptant." />
                <x-number-field name="warranty_days" label="Garantie habituelle" unit="jours" max="730"
                                :value="$supplier->warranty_days" hint="0 : sans garantie." />
                <div class="sm:col-span-2">
                    <label for="f-note" class="field-label">Note<span class="font-normal text-slate-500"> (facultatif)</span></label>
                    <textarea id="f-note" name="note" rows="3" maxlength="2000" class="field-input">{{ is_array(old('note')) ? '' : old('note', $supplier->note) }}</textarea>
                    @error('note')<p class="field-error">{{ $message }}</p>@enderror
                </div>
            </div>
        </fieldset>
        <div class="sticky bottom-16 mt-6 flex gap-3 border-t border-slate-200 bg-slate-50 py-3 lg:static lg:border-0 lg:bg-transparent">
            <button type="submit" class="btn-primary flex-1 sm:flex-none" :disabled="envoi">Enregistrer</button>
            <a href="{{ $back }}" class="btn-secondary">Annuler</a>
        </div>
    </form>
</x-layouts.app>
