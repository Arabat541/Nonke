<?php

namespace App\Actions\Cash;

use App\Actions\Cash\Concerns\ChecksCashEntry;
use App\Actions\Cash\Concerns\LocksShop;
use App\Enums\CashBucket;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Models\CashMovement;
use App\Models\User;
use App\Support\Cash;
use Illuminate\Auth\Access\AuthorizationException;

/** Dépense libre payée avec l'argent du tiroir ou du coffre (le coffre demande en plus `caisse.coffre`). */
class RecordExpense
{
    use ChecksCashEntry, LocksShop;

    public static function allowed(User $actor, int $shopId, ?CashPlace $place = null): bool
    {
        return $actor->can('caisse.sortie')
            && ($place !== CashPlace::Coffre || $actor->can('caisse.coffre'))
            && self::reachesShop($actor, $shopId);
    }

    /** Un jeton déjà utilisé renvoie la ligne existante sans rien écrire. */
    public function handle(User $actor, int $shopId, CashPlace $place, CashBucket $bucket, mixed $amount, ?string $reason, ?string $reference, ?string $idempotencyKey = null): CashMovement
    {
        if (! self::allowed($actor, $shopId, $place)) {
            throw new AuthorizationException;
        }

        $amount = $this->positiveAmount($amount);
        $reason = $this->requiredReason($reason);
        $reference = $this->referenceFor($bucket, $reference);

        return $this->onceInShopTransaction($shopId, $idempotencyKey, fn (string $key) => $this->movementWithKey($actor, $key), function () use ($actor, $shopId, $place, $bucket, $amount, $reason, $reference, $idempotencyKey) {
            $movement = Cash::write($shopId, $place, $bucket, -$amount, CashMovementType::Depense, $actor, null, $reason, $reference, $idempotencyKey);

            $this->logCash($actor, $movement, $shopId, 'Dépense enregistrée', [
                'place' => $place->value, 'bucket' => $bucket->value, 'amount' => $amount, 'reason' => $reason,
            ]);

            return $movement;
        });
    }
}
