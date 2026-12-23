<?php

namespace App\Actions\Suppliers;

use App\Actions\Suppliers\Concerns\WritesSupplierPayment;
use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\SupplierPaymentSource;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Paiement d'un fournisseur par une boutique, avec l'argent du tiroir, du coffre (`caisse.coffre` en plus), par la
 * banque ou hors caisse (patron seul). Permis pendant un inventaire et pour un fournisseur archivé : sa dette reste à régler.
 */
class RecordSupplierPayment
{
    use WritesSupplierPayment;

    public static function allowed(User $actor, int $shopId, SupplierPaymentSource $source = SupplierPaymentSource::Caisse, ?CashPlace $place = null): bool
    {
        return $actor->can('fournisseurs.payer')
            && ($source === SupplierPaymentSource::Caisse || $actor->isPatron())
            && ($place !== CashPlace::Coffre || $actor->can('caisse.coffre'))
            && self::reachesShop($actor, $shopId);
    }

    /**
     * Où l'argent peut être pris ou reçu, à l'écran : lieux de la caisse, et banque ou hors caisse pour le patron.
     *
     * @return array<string, string> valeur => libellé
     */
    public static function places(User $actor): array
    {
        return [
            CashPlace::Tiroir->value => CashPlace::Tiroir->label(),
            ...($actor->can('caisse.coffre') ? [CashPlace::Coffre->value => CashPlace::Coffre->label()] : []),
            ...($actor->isPatron() ? [
                SupplierPaymentSource::Banque->value => SupplierPaymentSource::Banque->label(),
                SupplierPaymentSource::HorsCaisse->value => SupplierPaymentSource::HorsCaisse->label(),
            ] : []),
        ];
    }

    /** $bucket : null pour la banque, obligatoire sinon. Un jeton déjà utilisé renvoie le paiement existant sans rien écrire. */
    public function handle(
        User $actor,
        Supplier $supplier,
        int $shopId,
        SupplierPaymentSource $source,
        ?CashPlace $place,
        ?CashBucket $bucket,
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
        [$bucket, $reference] = $this->paymentMeans($source, $bucket, $reference);
        $paidOn = $this->paymentDate($source, $paidOn);
        $note = $this->noteFor($note);

        return $this->onceInShopTransaction(
            $shopId,
            $key,
            fn (string $key) => $this->paymentWithKey($actor, $key),
            fn () => $this->writePayment($actor, $supplier, $shopId, $source, $place, $bucket, $amount, $reference, $paidOn, $note, $purchase, $key),
        );
    }
}
