<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Route;

/**
 * Entrées du menu visibles pour un utilisateur (selon son rôle et ses droits).
 * Une entrée dont la route n'existe pas encore n'apparaît pas.
 */
class Navigation
{
    /**
     * @return list<array{label: string, route: string, icon: string, active: string}>
     */
    public static function for(User $user): array
    {
        $items = [
            ['label' => 'Accueil', 'route' => 'dashboard', 'icon' => 'home', 'active' => 'dashboard', 'visible' => true],
            ['label' => 'Boutiques', 'route' => 'boutiques.index', 'icon' => 'store', 'active' => 'boutiques.*', 'visible' => $user->isPatron()],
            ['label' => 'Comptes', 'route' => 'utilisateurs.index', 'icon' => 'users', 'active' => 'utilisateurs.*', 'visible' => $user->isPatron()],
            ['label' => 'Journal', 'route' => 'journal.index', 'icon' => 'journal', 'active' => 'journal.*', 'visible' => $user->isPatron()],
            ['label' => 'Réglages', 'route' => 'reglages.edit', 'icon' => 'settings', 'active' => 'reglages.*', 'visible' => $user->can('parametres.gerer')],
        ];

        return array_values(array_map(
            fn (array $item) => array_diff_key($item, ['visible' => true]),
            array_filter($items, fn (array $item) => $item['visible'] && Route::has($item['route'])),
        ));
    }
}
