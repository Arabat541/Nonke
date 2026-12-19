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

    protected static function booted(): void
    {
        static::creating(function (Activity $activity) {
            $activity->ip_address ??= request()?->ip();
        });
    }
}
