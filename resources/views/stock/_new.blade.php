@if ($active === 'returns')
    <a href="{{ route('retours-fournisseur.create') }}" class="btn-primary" aria-label="Nouveau retour"><x-icon name="plus" /><span class="sm:hidden">Retour</span><span class="hidden sm:inline">Nouveau retour</span></a>
@elsecan('stock.acheter')
    <a href="{{ route('arrivages.create') }}" class="btn-primary" aria-label="Nouvelle facture"><x-icon name="plus" /><span class="sm:hidden">Facture</span><span class="hidden sm:inline">Nouvelle facture</span></a>
@endif
