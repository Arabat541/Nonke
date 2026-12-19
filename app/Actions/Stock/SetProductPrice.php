<?php

namespace App\Actions\Stock;

use App\Exceptions\StockRuleViolation;
use App\Models\Product;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Fixe le prix de vente et le seuil d'alerte d'un accessoire dans sa boutique (droit « fixer les prix »).
 */
class SetProductPrice
{
    public function handle(User $actor, Product $product, ?int $price, int $threshold, bool $confirmedBelowCost): void
    {
        if (! $actor->can('prix.fixer_occasion')) {
            throw new AuthorizationException;
        }

        if ($price !== null && $price !== $product->sale_price && $price < $product->average_cost && ! $confirmedBelowCost) {
            throw new StockRuleViolation(['sale_price' => "Ce prix est inférieur au coût moyen d'achat. Confirmez pour l'enregistrer."]);
        }

        $product->update(['sale_price' => $price, 'alert_threshold' => $threshold]);
    }
}
