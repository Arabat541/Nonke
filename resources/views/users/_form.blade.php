@csrf
@php $currentRole = old('role', $role); @endphp
<div class="space-y-6" x-data="{ role: @js($currentRole) }">
    <fieldset class="rounded-field border border-slate-200 bg-white p-4 sm:p-5">
        <legend class="px-1 text-sm font-semibold text-slate-900">Personne</legend>
        <div class="grid gap-4 sm:grid-cols-2">
            <x-field name="name" label="Nom complet" :value="$user->name" required maxlength="100" autocomplete="off" class="sm:col-span-2" />
            <x-field name="phone" label="Numéro de téléphone" type="tel" inputmode="tel" :value="$user->phone" required
                     hint="Sert d'identifiant pour se connecter." />
            <x-field name="email" label="E-mail" type="email" :value="$user->email" />
        </div>
    </fieldset>

    <fieldset class="rounded-field border border-slate-200 bg-white p-4 sm:p-5">
        <legend class="px-1 text-sm font-semibold text-slate-900">Rôle et boutique</legend>
        <div class="grid gap-2 sm:grid-cols-3" role="radiogroup" aria-label="Rôle">
            @foreach (config('nonke_permissions.roles') as $value => $label)
                <label class="flex min-h-12 cursor-pointer items-center gap-3 rounded-field border px-3 py-2"
                       :class="role === '{{ $value }}' ? 'border-primary bg-primary-light' : 'border-slate-300 bg-white'">
                    <input type="radio" name="role" value="{{ $value }}" x-model="role" class="size-4 accent-primary" @checked($currentRole === $value)>
                    <span class="text-sm font-medium text-slate-900">{{ $label }}</span>
                </label>
            @endforeach
        </div>
        @error('role')<p class="field-error">{{ $message }}</p>@enderror
        @if ($user->exists)
            <p class="mt-2 text-sm text-slate-500" x-show="role !== @js($role)" x-cloak>Changer de rôle remet les droits du compte aux valeurs par défaut du nouveau rôle.</p>
        @endif

        <div class="mt-4" x-show="role !== 'patron'">
            <label for="f-shop" class="field-label">Boutique</label>
            <select id="f-shop" name="shop_id" class="field-input" @error('shop_id') aria-invalid="true" @enderror>
                <option value="">Choisir…</option>
                @foreach ($shops as $s)
                    <option value="{{ $s->id }}" @selected((int) old('shop_id', $user->shop_id) === $s->id)>{{ $s->displayName() }}</option>
                @endforeach
            </select>
            @error('shop_id')<p class="field-error">{{ $message }}</p>@else
            <p class="mt-1.5 text-sm text-slate-500">Un gérant ou un vendeur ne travaille que dans cette boutique.</p>@enderror
        </div>
        <p class="mt-4 text-sm text-slate-500" x-show="role === 'patron'" x-cloak>Un patron voit et gère toutes les boutiques.</p>
    </fieldset>

    <fieldset class="rounded-field border border-slate-200 bg-white p-4 sm:p-5">
        <legend class="px-1 text-sm font-semibold text-slate-900">{{ $user->exists ? 'Réinitialiser le mot de passe' : 'Mot de passe' }}</legend>
        @if ($user->exists)
            <p class="mb-3 text-sm text-slate-500">Laissez vide pour garder le mot de passe actuel.</p>
        @endif
        <div class="grid gap-4 sm:grid-cols-2">
            <x-field name="password" label="Mot de passe" type="password" :required="! $user->exists" autocomplete="new-password"
                     hint="8 caractères minimum." />
            <x-field name="password_confirmation" label="Confirmation" type="password" :required="! $user->exists" autocomplete="new-password" />
        </div>
    </fieldset>
</div>

<div class="sticky bottom-16 mt-6 flex gap-3 border-t border-slate-200 bg-slate-50 py-3 lg:static lg:border-0 lg:bg-transparent">
    <button type="submit" class="btn-primary flex-1 sm:flex-none" :disabled="envoi">Enregistrer</button>
    <a href="{{ route('utilisateurs.index') }}" class="btn-secondary">Annuler</a>
</div>
