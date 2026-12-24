<x-layouts.guest title="Connexion">
    <div class="sm:rounded-lg sm:border sm:border-slate-200 sm:bg-white sm:p-8">
        <img src="/img/logo.png" alt="Nonké" width="480" height="385" class="h-auto w-40">
        <h1 class="mt-6 text-lg font-semibold text-slate-900">Connexion</h1>
        <p class="mt-1 text-sm text-slate-600">Entrez votre numéro et votre mot de passe.</p>

        <form method="POST" action="{{ route('login.store') }}" class="mt-6 space-y-5"
              x-data="{ envoi: false }" @submit="envoi = true">
            @csrf

            <div>
                <label for="phone" class="field-label">Numéro de téléphone</label>
                <input id="phone" name="phone" type="tel" inputmode="tel" autocomplete="username"
                       value="{{ old('phone') }}" required autofocus
                       class="field-input tabular" placeholder="07 00 00 00 00"
                       @error('phone') aria-invalid="true" aria-describedby="phone-error" @enderror>
                @error('phone')
                    <p id="phone-error" class="field-error" role="alert">{{ $message }}</p>
                @enderror
            </div>

            <div x-data="{ visible: false }">
                <label for="password" class="field-label">Mot de passe</label>
                <div class="relative">
                    <input id="password" name="password" :type="visible ? 'text' : 'password'" type="password"
                           autocomplete="current-password" required class="field-input pr-24"
                           @error('password') aria-invalid="true" @enderror>
                    <button type="button" @click="visible = !visible"
                            class="absolute inset-y-0 right-0 px-4 text-sm font-medium text-primary"
                            x-text="visible ? 'Masquer' : 'Afficher'">Afficher</button>
                </div>
                @error('password')
                    <p class="field-error" role="alert">{{ $message }}</p>
                @enderror
            </div>

            <button type="submit" class="btn-primary w-full" :disabled="envoi">
                <span x-show="!envoi">Se connecter</span>
                <span x-show="envoi" x-cloak>Connexion…</span>
            </button>
        </form>

        <p class="mt-6 text-sm text-slate-500">Mot de passe oublié ? Demandez au patron de le réinitialiser.</p>
    </div>
</x-layouts.guest>
