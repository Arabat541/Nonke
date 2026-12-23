<?php

namespace App\Actions\Cash\Concerns;

use App\Enums\CashBucket;
use App\Exceptions\StockRuleViolation;
use App\Models\User;

/** Contrôles communs aux saisies manuelles de caisse. */
trait ChecksCashEntry
{
    protected static function reachesShop(User $actor, int $shopId): bool
    {
        return $actor->isPatron() || $actor->shop_id === $shopId;
    }

    protected function positiveAmount(mixed $amount): int
    {
        if (! is_numeric($amount) || (int) $amount != $amount || (int) $amount <= 0) {
            throw new StockRuleViolation(['amount' => 'Le montant doit être un nombre entier de FCFA, supérieur à 0.']);
        }

        return (int) $amount;
    }

    /** Montant en plus ou en moins, jamais 0. */
    protected function signedAmount(mixed $amount): int
    {
        if (! is_numeric($amount) || (int) $amount != $amount || (int) $amount === 0) {
            throw new StockRuleViolation(['amount' => 'Le montant doit être un nombre entier de FCFA, différent de 0.']);
        }

        return (int) $amount;
    }

    /** Espèces : pas de référence. Mobile money : référence de la transaction obligatoire. */
    protected function referenceFor(CashBucket $bucket, ?string $reference): ?string
    {
        if ($bucket === CashBucket::Especes) {
            return null;
        }

        $reference = $reference !== null ? trim($reference) : '';
        if ($reference === '') {
            throw new StockRuleViolation(['reference' => 'La référence de la transaction est obligatoire en mobile money.']);
        }

        return mb_substr($reference, 0, 100);
    }

    protected function requiredReason(?string $reason): string
    {
        $reason = $reason !== null ? trim($reason) : '';
        if ($reason === '') {
            throw new StockRuleViolation(['reason' => 'Le motif est obligatoire.']);
        }
        if (mb_strlen($reason) > 255) {
            throw new StockRuleViolation(['reason' => 'Le motif ne doit pas dépasser 255 caractères.']);
        }

        return $reason;
    }
}
