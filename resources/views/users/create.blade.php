<x-layouts.app title="Nouveau compte">
    <x-page-header title="Nouveau compte" :back="route('utilisateurs.index')"
                   subtitle="Les droits par défaut du rôle sont donnés au compte ; vous pourrez les ajuster ensuite." />
    <form method="POST" action="{{ route('utilisateurs.store') }}" x-data="{ envoi: false }" @submit="envoi = true">
        @include('users._form')
    </form>
</x-layouts.app>
