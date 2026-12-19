<?php

namespace App\Support;

use App\Models\Shop;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;

/**
 * Boutique consultée pour la requête en cours.
 *
 * - Gérant / vendeur : toujours sa boutique, sans choix possible.
 * - Patron : la boutique choisie dans le sélecteur (session), ou null = toutes.
 * - Hors requête (console, file d'attente) : null, sauf dans runAs().
 */
class ShopContext
{
    public const SESSION_KEY = 'selected_shop_id';

    private ?int $override = null;

    private bool $overridden = false;

    public function shopId(): ?int
    {
        if ($this->overridden) {
            return $this->override;
        }

        $user = $this->user();

        if (! $user) {
            return null;
        }

        if (! $user->isPatron()) {
            return $user->shop_id;
        }

        $selected = session(self::SESSION_KEY);

        if ($selected && Shop::whereKey($selected)->where('is_active', true)->exists()) {
            return (int) $selected;
        }

        if ($selected) {
            session()->forget(self::SESSION_KEY);
        }

        return null;
    }

    public function shop(): ?Shop
    {
        $id = $this->shopId();

        return $id ? Shop::find($id) : null;
    }

    public function isAllShops(): bool
    {
        return $this->shopId() === null;
    }

    public function canSwitch(): bool
    {
        return (bool) $this->user()?->isPatron();
    }

    /**
     * Le patron choisit la boutique consultée (null = toutes).
     *
     * @throws AuthorizationException
     */
    public function select(?int $shopId): void
    {
        if (! $this->canSwitch()) {
            throw new AuthorizationException('Seul le patron choisit la boutique consultée.');
        }

        if ($shopId === null) {
            session()->forget(self::SESSION_KEY);

            return;
        }

        if (! Shop::whereKey($shopId)->where('is_active', true)->exists()) {
            throw new AuthorizationException('Cette boutique est archivée ou n\'existe pas.');
        }

        session([self::SESSION_KEY => $shopId]);
    }

    /**
     * Exécute $fn comme si la boutique $shopId était consultée (tâches de fond, commandes).
     */
    public function runAs(int $shopId, callable $fn): mixed
    {
        [$previous, $wasOverridden] = [$this->override, $this->overridden];
        [$this->override, $this->overridden] = [$shopId, true];

        try {
            return $fn();
        } finally {
            [$this->override, $this->overridden] = [$previous, $wasOverridden];
        }
    }

    private function user(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }
}
