<?php

namespace App\Actions\Cash\Concerns;

use App\Models\Shop;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** Verrou de la boutique (premier ordre de toute transaction qui écrit dans la caisse) et journal `caisse`. */
trait LocksShop
{
    protected function lockShop(int $shopId): Shop
    {
        return Shop::whereKey($shopId)->lockForUpdate()->firstOrFail();
    }

    protected function logCash(User $actor, ?Model $subject, int $shopId, string $description, array $properties = []): void
    {
        $log = activity('caisse')->causedBy($actor)->withProperties($properties)
            ->tap(fn ($activity) => $activity->shop_id = $shopId);

        if ($subject) {
            $log->performedOn($subject);
        }

        $log->log($description);
    }
}
