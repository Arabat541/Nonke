<x-layouts.app title="Nouvelle boutique">
    <x-page-header title="Nouvelle boutique" :back="route('boutiques.index')" />
    <form method="POST" action="{{ route('boutiques.store') }}" enctype="multipart/form-data"
          x-data="{ envoi: false }" @submit="envoi = true">
        @include('shops._form')
    </form>
</x-layouts.app>
