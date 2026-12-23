<?php

namespace App\Actions\Suppliers\Concerns;

use App\Actions\Cash\Concerns\ChecksCashEntry;
use App\Actions\Cash\Concerns\LocksShop;
use App\Enums\CashBucket;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Enums\SupplierEntryType;
use App\Enums\SupplierPaymentKind;
use App\Enums\SupplierPaymentSource;
use App\Exceptions\StockRuleViolation;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Support\Cash;
use App\Support\SupplierAccount;
use Illuminate\Database\Eloquent\Collection;

/** Écriture d'un paiement fournisseur : document, ligne de caisse s'il en vient, une ligne de compte par facture réglée. */
trait WritesSupplierPayment
{
    use ChecksCashEntry, LocksShop;

    /**
     * À appeler dans une transaction qui a verrouillé la boutique, droits déjà vérifiés, montant, référence et date
     * déjà contrôlés (positiveAmount, referenceFor, paymentDate). Sans facture choisie, la date limite la plus ancienne
     * est réglée d'abord. Le reste dû est relu ici : un écran resté ouvert ne paie jamais trop.
     */
    protected function writePayment(
        User $actor,
        Supplier $supplier,
        int $shopId,
        SupplierPaymentSource $source,
        ?CashPlace $place,
        CashBucket $bucket,
        int $amount,
        ?string $reference,
        string $paidOn,
        ?string $note,
        ?Purchase $purchase,
        ?string $key,
    ): SupplierPayment {
        if ($source === SupplierPaymentSource::Caisse && $place === null) {
            throw new StockRuleViolation(['place' => 'Choisissez le tiroir ou le coffre.']);
        }

        $before = SupplierAccount::balance($supplier->id, $shopId);
        $targets = $this->paymentTargets($supplier, $shopId, $purchase);
        $due = (int) $targets->sum('due');
        if ($amount > $due) {
            throw new StockRuleViolation(['amount' => 'Reste à payer : '.fcfa($due).'.']);
        }

        $payment = SupplierPayment::create([
            'shop_id' => $shopId,
            'supplier_id' => $supplier->id,
            'kind' => SupplierPaymentKind::Paiement,
            'source' => $source,
            'method' => $bucket->method(),
            'network' => $bucket->network(),
            'reference' => $reference,
            'amount' => $amount,
            'paid_on' => $paidOn,
            'note' => $note,
            'user_id' => $actor->id,
            'idempotency_key' => $key,
        ]);

        if ($source === SupplierPaymentSource::Caisse) {
            Cash::write($shopId, $place, $bucket, -$amount, CashMovementType::Fournisseur, $actor, $payment, mb_substr("Paiement fournisseur {$supplier->name}", 0, 255), $reference);
        }

        $left = $amount;
        foreach ($targets as $target) {
            if ($left === 0) {
                break;
            }
            $part = min($left, $target->due);
            SupplierAccount::charge($target, SupplierEntryType::Paiement, -$part, $payment, $actor);
            $left -= $part;
        }

        $this->logSupplier($actor, $payment, 'Fournisseur payé', [
            'supplier' => $supplier->name, 'source' => $source->value,
            'place' => $source === SupplierPaymentSource::Caisse ? $place->value : null,
            'bucket' => $bucket->value, 'amount' => $amount, 'reference' => $reference, 'paid_on' => $paidOn, 'note' => $note,
            'balance_before' => $before, 'balance_after' => $before - $amount,
        ]);

        return $payment;
    }

    /** Caisse : toujours aujourd'hui. Hors caisse : aujourd'hui par défaut, jamais dans le futur. */
    protected function paymentDate(SupplierPaymentSource $source, ?string $paidOn): string
    {
        if ($source === SupplierPaymentSource::Caisse || $paidOn === null || trim($paidOn) === '') {
            return today()->toDateString();
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $paidOn);
        if (! $date || $date->format('Y-m-d') !== $paidOn) {
            throw new StockRuleViolation(['paid_on' => 'La date du paiement est invalide.']);
        }
        if ($paidOn > today()->toDateString()) {
            throw new StockRuleViolation(['paid_on' => 'La date du paiement ne peut pas être dans le futur.']);
        }

        return $paidOn;
    }

    /** Journal `fournisseur`, dans la boutique du compte. */
    protected function logSupplier(User $actor, SupplierPayment $payment, string $description, array $properties): void
    {
        activity('fournisseur')->performedOn($payment)->causedBy($actor)->withProperties($properties)
            ->tap(fn ($activity) => $activity->shop_id = $payment->shop_id)
            ->log($description);
    }

    /** @return Collection<int, Purchase> factures à régler, avec leur reste dans `due` */
    private function paymentTargets(Supplier $supplier, int $shopId, ?Purchase $purchase): Collection
    {
        if ($purchase && ($purchase->supplier_id !== $supplier->id || $purchase->shop_id !== $shopId)) {
            throw new StockRuleViolation(['purchase_id' => "Cette facture n'appartient pas à ce compte fournisseur."]);
        }

        $open = SupplierAccount::openPurchases($shopId, $supplier->id);

        return $purchase ? $open->where('id', $purchase->id)->values() : $open;
    }
}
