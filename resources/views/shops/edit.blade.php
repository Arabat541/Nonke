<x-layouts.app :title="$shop->displayName()">
    <x-page-header :title="$shop->displayName()" :back="route('boutiques.index')"
                   :subtitle="$shop->is_active ? null : 'Boutique archivée : ses comptes ne peuvent pas se connecter.'" />
    <form method="POST" action="{{ route('boutiques.update', $shop) }}" enctype="multipart/form-data"
          x-data="{ envoi: false }" @submit="envoi = true">
        @method('PUT')
        @include('shops._form')
    </form>

    <section class="mt-8 rounded-field border border-slate-200 bg-white p-4 sm:p-5">
        @if ($shop->is_active)
            <h2 class="text-sm font-semibold text-slate-900">Archiver la boutique</h2>
            <p class="mt-1 text-sm text-slate-600">La boutique disparaît du sélecteur et ses comptes ne peuvent plus se connecter. Son historique est conservé ; vous pourrez la réactiver.</p>
            <form method="POST" action="{{ route('boutiques.archive', $shop) }}" class="mt-3"
                  onsubmit="return confirm('Archiver {{ addslashes($shop->displayName()) }} ?')">
                @csrf @method('PATCH')
                <button class="btn-danger">Archiver</button>
            </form>
        @else
            <h2 class="text-sm font-semibold text-slate-900">Réactiver la boutique</h2>
            <form method="POST" action="{{ route('boutiques.restore', $shop) }}" class="mt-3">
                @csrf @method('PATCH')
                <button class="btn-secondary">Réactiver</button>
            </form>
        @endif
    </section>
</x-layouts.app>
