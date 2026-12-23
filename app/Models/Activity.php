<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Spatie\Activitylog\Models\Activity as SpatieActivity;

/**
 * Ligne du journal d'activité, rattachée à la boutique consultée au moment de l'action
 * (vide pour une action du patron en vue « toutes les boutiques »).
 */
class Activity extends SpatieActivity
{
    use BelongsToShop;

    protected static bool $shopRequired = false;

    /** Fiche commune à toutes les boutiques : la ligne reste sans boutique, même écrite par un gérant ou un vendeur. */
    public bool $sharedRecord = false;

    protected static function booted(): void
    {
        static::creating(function (Activity $activity) {
            $activity->ip_address ??= request()?->ip();
            // Passe après BelongsToShop, qui impose sa boutique à un non-patron.
            if ($activity->sharedRecord) {
                $activity->shop_id = null;
            }
        });
    }
}
