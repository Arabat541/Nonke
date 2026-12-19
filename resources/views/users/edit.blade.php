<x-layouts.app :title="$user->name">
    <x-page-header :title="$user->name" :back="route('utilisateurs.index')"
                   :subtitle="$user->is_active ? null : 'Compte désactivé : il ne peut pas se connecter.'">
        <x-slot:actions>
            <a href="{{ route('utilisateurs.droits.edit', $user) }}" class="btn-secondary">Droits</a>
        </x-slot:actions>
    </x-page-header>

    <form method="POST" action="{{ route('utilisateurs.update', $user) }}" x-data="{ envoi: false }" @submit="envoi = true">
        @method('PUT')
        @include('users._form')
    </form>

    @unless ($user->is(auth()->user()))
        <section class="mt-8 rounded-field border border-slate-200 bg-white p-4 sm:p-5">
            <h2 class="text-sm font-semibold text-slate-900">{{ $user->is_active ? 'Désactiver le compte' : 'Réactiver le compte' }}</h2>
            <p class="mt-1 text-sm text-slate-600">
                {{ $user->is_active ? 'La personne est déconnectée et ne peut plus se connecter. Son historique est conservé.' : 'La personne pourra de nouveau se connecter avec son mot de passe.' }}
            </p>
            <form method="POST" action="{{ route('utilisateurs.toggle', $user) }}" class="mt-3"
                  @if ($user->is_active) onsubmit="return confirm('Désactiver le compte de {{ addslashes($user->name) }} ?')" @endif>
                @csrf @method('PATCH')
                <button class="{{ $user->is_active ? 'btn-danger' : 'btn-secondary' }}">{{ $user->is_active ? 'Désactiver' : 'Réactiver' }}</button>
            </form>
        </section>
    @endunless
</x-layouts.app>
