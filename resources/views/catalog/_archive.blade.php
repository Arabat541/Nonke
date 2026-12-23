<section class="mt-8 rounded-field border border-slate-200 bg-white p-4 sm:p-5">
    @if ($item->is_active)
        <h2 class="text-sm font-semibold text-slate-900">Archiver</h2>
        <p class="mt-1 text-sm text-slate-600">Il n'est plus proposé dans les factures fournisseurs. Le stock existant et l'historique restent.</p>
        <form method="POST" action="{{ $archive }}" class="mt-3">
            @csrf @method('PATCH')
            <button class="btn-danger">Archiver</button>
        </form>
    @else
        <h2 class="text-sm font-semibold text-slate-900">Réactiver</h2>
        <form method="POST" action="{{ $restore }}" class="mt-3">
            @csrf @method('PATCH')
            <button class="btn-secondary">Réactiver</button>
        </form>
    @endif
</section>
