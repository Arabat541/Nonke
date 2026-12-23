<?php

namespace App\Actions\Suppliers;

use App\Actions\Suppliers\Concerns\WritesSupplierPayment;
use App\Enums\CashBucket;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Enums\SupplierEntryType;
use App\Enums\SupplierPaymentKind;
use App\Enums\SupplierPaymentSource;
use App\Exceptions\StockRuleViolation;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Support\SupplierAccount;
use Illuminate\Auth\Access\AuthorizationException;

/** Le fournisseur rend en argent tout ou partie de l'avoir disponible d'une boutique : dans sa caisse, ou par la banque ou hors caisse (patron). */
class RefundSupplierCredit
{
    use WritesSupplierPayment;

    /** Mêmes droits que pour payer. */
    public static function allowed(User $actor, int $shopId, SupplierPaymentSource $source = SupplierPaymentSource::Caisse, ?CashPlace $place = null): bool
    {
        return RecordSupplierPayment::allowed($actor, $shopId, $source, $place);
    }

    /** Un jeton déjà utilisé renvoie le remboursement existant sans rien écrire. */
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
        string $key,
    ): SupplierPayment {
        if (! self::allowed($actor, $shopId, $source, $place)) {
            throw new AuthorizationException;
        }

        $amount = $this->positiveAmount($amount);
        [$bucket, $reference] = $this->paymentMeans($source, $bucket, $reference);
        $paidOn = $this->paymentDate($source, $paidOn);
        $note = $this->noteFor($note);

        return $this->onceInShopTransaction($shopId, $key, fn (string $key) => $this->paymentWithKey($actor, $key), function () use ($actor, $supplier, $shopId, $source, $place, $bucket, $amount, $reference, $paidOn, $note, $key) {
            $credit = SupplierAccount::credit($shopId, $supplier->id);
            if ($amount > $credit) {
                throw new StockRuleViolation(['amount' => 'Avoir disponible : '.fcfa($credit).'.']);
            }

            $before = SupplierAccount::balance($supplier->id, $shopId);
            $payment = $this->writeDocument($actor, $supplier, $shopId, $source, $place, $bucket, $amount, CashMovementType::RemboursementFournisseur, "Avoir remboursé par {$supplier->name}", [
                'kind' => SupplierPaymentKind::RemboursementAvoir,
                'reference' => $reference,
                'paid_on' => $paidOn,
                'note' => $note,
                'idempotency_key' => $key,
            ]);
            SupplierAccount::creditEntry($shopId, $supplier->id, SupplierEntryType::RemboursementAvoir, $amount, $payment, $actor);

            $this->logSupplier($actor, $payment, 'Avoir remboursé', [
                'supplier' => $supplier->name, 'source' => $source->value,
                'place' => $source === SupplierPaymentSource::Caisse ? $place->value : null,
                'bucket' => $bucket?->value, 'amount' => $amount, 'reference' => $reference, 'paid_on' => $paidOn, 'note' => $note,
                'balance_before' => $before, 'balance_after' => $before + $amount,
            ]);

            return $payment;
        });
    }
}
