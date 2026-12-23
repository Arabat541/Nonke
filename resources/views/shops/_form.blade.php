@csrf
<div class="space-y-6">
    <fieldset class="rounded-field border border-slate-200 bg-white p-4 sm:p-5">
        <legend class="px-1 text-sm font-semibold text-slate-900">Identité</legend>
        <div class="grid gap-4 sm:grid-cols-2">
            <x-field name="name" label="Nom commercial" :value="$shop->name" required maxlength="100"
                     hint="Imprimé sur les reçus et les contrats." />
            <x-field name="city" label="Ville" :value="$shop->city" required maxlength="100" />
            <x-field name="address" label="Adresse" :value="$shop->address" class="sm:col-span-2" maxlength="255"
                     hint="Quartier, repère : ce que le client lira sur son reçu." />
            <x-field name="phone_1" label="Numéro principal" type="tel" inputmode="tel" :value="$shop->phone_1" />
            <x-field name="phone_2" label="Second numéro" type="tel" inputmode="tel" :value="$shop->phone_2" />
        </div>
    </fieldset>

    <fieldset class="rounded-field border border-slate-200 bg-white p-4 sm:p-5">
        <legend class="px-1 text-sm font-semibold text-slate-900">Reçus et impression</legend>
        <div class="grid gap-4 sm:grid-cols-2">
            <x-field name="receipt_prefix" label="Préfixe des reçus" :value="$shop->receipt_prefix" required
                     maxlength="6" autocapitalize="characters" class="sm:col-span-2"
                     hint="2 à 6 lettres ou chiffres, propre à cette boutique. Exemple : ABG donne ABG-000123." />
            <x-field name="thermal_printer" label="Imprimante de tickets 58 mm" :value="$shop->thermal_printer" maxlength="100" />
            <x-field name="a5_printer" label="Imprimante A5" :value="$shop->a5_printer" maxlength="100" />
        </div>
    </fieldset>

    <fieldset class="rounded-field border border-slate-200 bg-white p-4 sm:p-5">
        <legend class="px-1 text-sm font-semibold text-slate-900">Contrat de crédit</legend>
        <p class="mb-3 text-sm text-slate-600">Imprimé sur les contrats. Une ligne vide n'apparaît pas : complétez-les avant le premier vrai contrat.</p>
        <div class="grid gap-4 sm:grid-cols-2">
            <x-field name="rccm" label="Numéro RCCM" :value="$shop->rccm" maxlength="60" />
            <x-field name="tax_number" label="Compte contribuable" :value="$shop->tax_number" maxlength="60" />
            <x-field name="mobile_money_phone" label="Numéro mobile money de la boutique" type="tel" inputmode="tel" :value="$shop->mobile_money_phone" />
        </div>
    </fieldset>

    <fieldset class="rounded-field border border-slate-200 bg-white p-4 sm:p-5">
        <legend class="px-1 text-sm font-semibold text-slate-900">Logo</legend>
        @if ($shop->logo_path)
            <img src="{{ Storage::disk('public')->url($shop->logo_path) }}" alt="Logo actuel" class="mb-3 h-16 w-auto rounded border border-slate-200">
        @endif
        <label for="f-logo" class="field-label">Fichier image <span class="font-normal text-slate-500">(facultatif)</span></label>
        <input id="f-logo" name="logo" type="file" accept="image/png,image/jpeg,image/webp"
               class="block w-full text-sm text-slate-700 file:mr-3 file:h-11 file:cursor-pointer file:rounded-field file:border-0 file:bg-primary-light file:px-4 file:font-semibold file:text-primary-dark">
        @error('logo')<p class="field-error">{{ $message }}</p>@else
        <p class="mt-1.5 text-sm text-slate-500">PNG, JPEG ou WebP, 2 Mo au plus. Sans logo, les reçus impriment le nom seul.</p>@enderror
    </fieldset>
</div>

<div class="sticky bottom-16 mt-6 flex gap-3 border-t border-slate-200 bg-slate-50 py-3 lg:static lg:border-0 lg:bg-transparent">
    <button type="submit" class="btn-primary flex-1 sm:flex-none" :disabled="envoi">Enregistrer</button>
    <a href="{{ route('boutiques.index') }}" class="btn-secondary">Annuler</a>
</div>
