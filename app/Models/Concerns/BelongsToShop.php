<?php

namespace App\Models\Concerns;

use App\Exceptions\MissingShopContext;
use App\Models\Shop;
use App\Models\User;
use App\Support\ShopContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/**
 * À poser sur chaque modèle propre à une boutique (colonne shop_id).
 *
 * - Lecture : filtre automatique sur la boutique consultée (aucun filtre pour le patron en vue « toutes »).
 * - Écriture : un gérant ou un vendeur écrit toujours dans sa boutique, quelle que soit la valeur envoyée.
 *
 * Un modèle dont shop_id peut rester vide (ex. journal) déclare : protected static bool $shopRequired = false;
 */
trait BelongsToShop
{
    public static function bootBelongsToShop(): void
    {
        static::addGlobalScope('shop', function (Builder $query) {
            $shopId = app(ShopContext::class)->shopId();

            if ($shopId !== null) {
                $query->where($query->getModel()->qualifyColumn('shop_id'), $shopId);
            }
        });

        static::creating(function (Model $model) {
            $shopId = app(ShopContext::class)->shopId();

            if (static::actorIsRestrictedToOneShop()) {
                $model->shop_id = $shopId;
            } elseif (! array_key_exists('shop_id', $model->getAttributes())) {
                // Le patron peut fixer explicitement la boutique, ou explicitement « aucune ».
                $model->shop_id = $shopId;
            }

            if ($model->shop_id === null && static::shopIsRequired()) {
                throw new MissingShopContext;
            }
        });

        static::updating(function (Model $model) {
            if ($model->isDirty('shop_id') && static::actorIsRestrictedToOneShop()) {
                $model->shop_id = $model->getOriginal('shop_id');
            }
        });
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    protected static function shopIsRequired(): bool
    {
        return ! property_exists(static::class, 'shopRequired') || static::$shopRequired;
    }

    protected static function actorIsRestrictedToOneShop(): bool
    {
        $user = Auth::user();

        return $user instanceof User && ! $user->isPatron();
    }
}
