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

    /** Clé (utilisateur + choix en session) pour laquelle la boutique a été résolue. */
    private ?string $resolvedFor = null;

    private ?Shop $resolvedShop = null;

    public function shopId(): ?int
    {
        if ($this->overridden) {
            return $this->override;
        }

        return $this->resolve()?->id;
    }

    public function shop(): ?Shop
    {
        if ($this->overridden) {
            return $this->override ? Shop::find($this->override) : null;
        }

        return $this->resolve();
    }

    /**
     * Résout la boutique une seule fois par utilisateur et par choix du patron
     * (le filtre automatique interroge le contexte à chaque requête SQL).
     */
    private function resolve(): ?Shop
    {
        $user = $this->user();
        $selected = $user?->isPatron() ? session(self::SESSION_KEY) : null;
        $key = $user ? $user->getKey().'|'.($user->isPatron() ? 'p' : 's').'|'.$selected : 'invite';

        if ($this->resolvedFor === $key) {
            return $this->resolvedShop;
        }

        $shop = null;

        if ($user && ! $user->isPatron()) {
            $shop = $user->shop_id ? Shop::find($user->shop_id) : null;
        } elseif ($user && $selected) {
            $shop = Shop::whereKey($selected)->where('is_active', true)->first();

            if (! $shop) {
                session()->forget(self::SESSION_KEY);
                $key = $user->getKey().'|p|';
            }
        }

        [$this->resolvedFor, $this->resolvedShop] = [$key, $shop];

        return $shop;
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

        $this->resolvedFor = null;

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
