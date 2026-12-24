<?php

namespace App\Support;

use App\Http\Controllers\CashController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

/**
 * Entrées du menu visibles pour un utilisateur (selon son rôle et ses droits).
 * Une entrée dont la route n'existe pas encore n'apparaît pas.
 */
class Navigation
{
    /**
     * @return list<array{label: string, group?: string, route: string, icon: string, active: string}>
     */
    public static function for(User $user): array
    {
        $items = [
            ['label' => 'Accueil', 'group' => 'Au quotidien', 'route' => 'dashboard', 'icon' => 'home', 'active' => 'dashboard', 'visible' => true],
            ['label' => 'Vendre', 'group' => 'Au quotidien', 'route' => 'ventes.create', 'icon' => 'cart', 'active' => 'ventes.create|trocs.create|credits.create', 'visible' => $user->can('ventes.vendre')],
            ['label' => 'Ventes', 'group' => 'Au quotidien', 'route' => 'ventes.index', 'icon' => 'receipt', 'active' => 'ventes.index|ventes.show', 'visible' => $user->can('ventes.vendre')],
            ['label' => 'Stock', 'group' => 'Au quotidien', 'route' => 'stock.devices', 'icon' => 'box', 'active' => 'stock.*|appareils.*|accessoires-stock.*|arrivages.*|retours-fournisseur.*', 'visible' => true],
            ['label' => 'Clients', 'group' => 'Au quotidien', 'route' => 'clients.index', 'icon' => 'users', 'active' => 'clients.*', 'visible' => $user->can('ventes.vendre')],
            ['label' => 'Crédits', 'group' => 'Au quotidien', 'route' => 'credits.index', 'icon' => 'calendar', 'active' => 'credits.index|credits.show|credits.edit', 'visible' => $user->can('ventes.vendre')],
            ['label' => 'Caisse', 'group' => 'Au quotidien', 'route' => 'caisse.index', 'icon' => 'cash', 'active' => 'caisse.*', 'visible' => $user->canAny(CashController::ACCESS)],
            ['label' => 'SAV', 'group' => 'Au quotidien', 'route' => 'sav.index', 'icon' => 'wrench', 'active' => 'sav.*', 'visible' => $user->can('ventes.vendre')],
            ['label' => 'Transferts', 'group' => 'Stock et fournisseurs', 'route' => 'transferts.index', 'icon' => 'swap', 'active' => 'transferts.*', 'visible' => $user->can('transferts.valider')],
            ['label' => 'Inventaires', 'group' => 'Stock et fournisseurs', 'route' => 'inventaires.index', 'icon' => 'clipboard', 'active' => 'inventaires.*', 'visible' => $user->can('inventaires.faire')],
            ['label' => 'Fournisseurs', 'group' => 'Stock et fournisseurs', 'route' => 'fournisseurs.index', 'icon' => 'truck', 'active' => 'fournisseurs.*|paiements-fournisseur.*', 'visible' => SupplierAccess::seesSuppliers($user)],
            ['label' => 'Rapports', 'group' => 'Gestion', 'route' => 'rapports.index', 'icon' => 'chart', 'active' => 'rapports.*', 'visible' => $user->can('rapports.voir')],
            ['label' => 'Catalogue', 'group' => 'Gestion', 'route' => 'catalogue.index', 'icon' => 'tag', 'active' => 'catalogue.*|modeles.*|accessoires.*', 'visible' => $user->isPatron()],
            ['label' => 'Boutiques', 'group' => 'Gestion', 'route' => 'boutiques.index', 'icon' => 'store', 'active' => 'boutiques.*', 'visible' => $user->isPatron()],
            ['label' => 'Comptes', 'group' => 'Gestion', 'route' => 'utilisateurs.index', 'icon' => 'key', 'active' => 'utilisateurs.*', 'visible' => $user->isPatron()],
            ['label' => 'Journal', 'group' => 'Gestion', 'route' => 'journal.index', 'icon' => 'journal', 'active' => 'journal.*', 'visible' => $user->isPatron()],
            ['label' => 'Réglages', 'group' => 'Gestion', 'route' => 'reglages.edit', 'icon' => 'settings', 'active' => 'reglages.*', 'visible' => $user->can('parametres.gerer')],
        ];

        return array_values(array_map(
            fn (array $item) => array_diff_key($item, ['visible' => true]),
            array_filter($items, fn (array $item) => $item['visible'] && Route::has($item['route'])),
        ));
    }

    /**
     * Vrai si la page courante appartient à l'entrée (motifs de routes séparés par « | »).
     */
    public static function isActive(array $item): bool
    {
        return request()->routeIs(...explode('|', $item['active']));
    }

    /**
     * Entrées de la barre du bas (téléphone) : 5 au plus. Au-delà, les 4 premières puis « Plus », qui ouvre le menu complet.
     *
     * @return list<array{label: string, group?: string, route: string, icon: string, active: string}>
     */
    public static function bottom(User $user): array
    {
        $items = self::for($user);
        if (count($items) <= 5) {
            return $items;
        }

        $more = array_slice($items, 4);

        return [
            ...array_slice($items, 0, 4),
            ['label' => 'Plus', 'route' => 'menu', 'icon' => 'menu', 'active' => 'menu|'.implode('|', array_column($more, 'active'))],
        ];
    }
}
