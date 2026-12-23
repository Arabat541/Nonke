<?php

namespace App\Actions\Cash;

use App\Actions\Cash\Concerns\ChecksCashEntry;
use App\Actions\Cash\Concerns\LocksShop;
use App\Enums\CashBucket;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Exceptions\StockRuleViolation;
use App\Models\CashMovement;
use App\Models\User;
use App\Support\Cash;
use Illuminate\Auth\Access\AuthorizationException;

/** Ajustement du patron : corrige un solde, dans un sens ou dans l'autre (peut le rendre négatif), avec un motif. */
class AdjustCash
{
    use ChecksCashEntry, LocksShop;

    public static function allowed(User $actor, int $shopId): bool
    {
        return $actor->can('caisse.ajuster') && self::reachesShop($actor, $shopId);
    }

    /** Un jeton déjà utilisé renvoie la ligne existante sans rien écrire. */
    public function handle(User $actor, int $shopId, CashPlace $place, CashBucket $bucket, mixed $signedAmount, ?string $reason, ?string $idempotencyKey = null): CashMovement
    {
        if (! self::allowed($actor, $shopId)) {
            throw new AuthorizationException;
        }

        if (! is_numeric($signedAmount) || (int) $signedAmount != $signedAmount || (int) $signedAmount === 0) {
            throw new StockRuleViolation(['amount' => 'Le montant doit être un nombre entier de FCFA, différent de 0.']);
        }
        $signedAmount = (int) $signedAmount;
        $reason = $this->requiredReason($reason);

        return $this->onceInShopTransaction($shopId, $idempotencyKey, $this->movementWithKey(...), function () use ($actor, $shopId, $place, $bucket, $signedAmount, $reason, $idempotencyKey) {
            $movement = Cash::write($shopId, $place, $bucket, $signedAmount, CashMovementType::Ajustement, $actor, null, $reason, null, $idempotencyKey);

            $this->logCash($actor, $movement, $shopId, 'Caisse ajustée', [
                'place' => $place->value, 'bucket' => $bucket->value, 'amount' => $signedAmount, 'reason' => $reason,
            ]);

            return $movement;
        });
    }
}
