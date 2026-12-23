<?php

namespace App\Actions\Suppliers;

use App\Actions\Cash\Concerns\ChecksCashEntry;
use App\Actions\Cash\Concerns\LocksShop;
use App\Actions\Suppliers\Concerns\WritesSupplierCorrection;
use App\Models\Purchase;
use App\Models\SupplierLedgerEntry;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Erreur de saisie rattrapée par le patron sur une facture, en plus ou en moins, avec un motif. Ne touche ni la caisse,
 * ni le stock, ni le total facturé. Permise pour un fournisseur archivé.
 */
class CorrectSupplierAccount
{
    use ChecksCashEntry, LocksShop, WritesSupplierCorrection;

    public static function allowed(User $actor): bool
    {
        return $actor->isPatron();
    }

    /** Un jeton déjà utilisé renvoie la ligne existante sans rien écrire. */
    public function handle(User $actor, Purchase $purchase, mixed $amount, ?string $reason, string $key): SupplierLedgerEntry
    {
        if (! self::allowed($actor)) {
            throw new AuthorizationException;
        }

        $amount = $this->signedAmount($amount);
        $reason = $this->requiredReason($reason);

        return $this->onceInShopTransaction(
            $purchase->shop_id,
            $key,
            fn (string $key) => SupplierLedgerEntry::withoutGlobalScopes()->where('idempotency_key', $key)->first(),
            fn () => $this->writeCorrection(
                $actor, Purchase::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($purchase->id), $amount, $reason, $key,
            ),
        );
    }
}
