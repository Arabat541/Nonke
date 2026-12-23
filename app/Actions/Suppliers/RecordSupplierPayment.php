<?php

namespace App\Actions\Suppliers;

use App\Actions\Suppliers\Concerns\WritesSupplierPayment;
use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\SupplierPaymentSource;
use App\Exceptions\StockRuleViolation;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Paiement d'un fournisseur par une boutique, avec l'argent du tiroir, du coffre (`caisse.coffre` en plus) ou hors
 * caisse (patron seul). Permis pendant un inventaire et pour un fournisseur archivé : sa dette reste à régler.
 */
class RecordSupplierPayment
{
    use WritesSupplierPayment;

    public static function allowed(User $actor, int $shopId, SupplierPaymentSource $source = SupplierPaymentSource::Caisse, ?CashPlace $place = null): bool
    {
        return $actor->can('fournisseurs.payer')
            && ($source !== SupplierPaymentSource::HorsCaisse || $actor->isPatron())
            && ($place !== CashPlace::Coffre || $actor->can('caisse.coffre'))
            && self::reachesShop($actor, $shopId);
    }

    /** Un jeton déjà utilisé renvoie le paiement existant sans rien écrire. */
    public function handle(
        User $actor,
        Supplier $supplier,
        int $shopId,
        SupplierPaymentSource $source,
        ?CashPlace $place,
        CashBucket $bucket,
        mixed $amount,
        ?string $reference,
        ?string $paidOn,
        ?string $note,
        ?Purchase $purchase,
        string $key,
    ): SupplierPayment {
        if (! self::allowed($actor, $shopId, $source, $place)) {
            throw new AuthorizationException;
        }

        $amount = $this->positiveAmount($amount);
        $reference = $this->referenceFor($bucket, $reference);
        $paidOn = $this->paymentDate($source, $paidOn);
        $note = trim((string) $note) ?: null;
        if (mb_strlen((string) $note) > 255) {
            throw new StockRuleViolation(['note' => 'La note ne doit pas dépasser 255 caractères.']);
        }

        return $this->onceInShopTransaction(
            $shopId,
            $key,
            fn (string $key) => SupplierPayment::withoutGlobalScopes()->where('idempotency_key', $key)->first(),
            fn () => $this->writePayment($actor, $supplier, $shopId, $source, $place, $bucket, $amount, $reference, $paidOn, $note, $purchase, $key),
        );
    }
}
