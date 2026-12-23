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

/** Passage d'argent du coffre au tiroir : une sortie du coffre et l'entrée correspondante dans le tiroir. */
class MoveSafeToDrawer
{
    use ChecksCashEntry, LocksShop;

    public static function allowed(User $actor, int $shopId): bool
    {
        return $actor->can('caisse.coffre') && self::reachesShop($actor, $shopId);
    }

    /** Renvoie la sortie du coffre, qui porte le jeton ; un jeton déjà utilisé la renvoie sans rien écrire. */
    public function handle(User $actor, int $shopId, CashBucket $bucket, mixed $amount, ?string $reason, ?string $reference, ?string $idempotencyKey = null): CashMovement
    {
        if (! self::allowed($actor, $shopId)) {
            throw new AuthorizationException;
        }

        $amount = $this->positiveAmount($amount);
        $reference = $this->referenceFor($bucket, $reference);
        $reason = $reason !== null && trim($reason) !== '' ? mb_substr(trim($reason), 0, 255) : null;

        return $this->onceInShopTransaction($shopId, $idempotencyKey, fn (string $key) => $this->movementWithKey($actor, $key), function () use ($actor, $shopId, $bucket, $amount, $reason, $reference, $idempotencyKey) {
            $out = Cash::write($shopId, CashPlace::Coffre, $bucket, -$amount, CashMovementType::DepuisCoffre, $actor, null, $reason, $reference, $idempotencyKey);
            Cash::write($shopId, CashPlace::Tiroir, $bucket, $amount, CashMovementType::VersTiroir, $actor, null, $reason, $reference);

            $this->logCash($actor, null, $shopId, 'Argent passé du coffre au tiroir', [
                'place' => CashPlace::Coffre->value, 'bucket' => $bucket->value, 'amount' => $amount, 'reason' => $reason,
            ]);

            return $out;
        });
    }
}
