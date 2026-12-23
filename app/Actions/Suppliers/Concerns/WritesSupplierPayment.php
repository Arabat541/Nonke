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
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;

/** Écriture d'un paiement fournisseur, de son annulation ou d'un avoir remboursé : document, et ligne de caisse s'il en vient. */
trait WritesSupplierPayment
{
    use ChecksCashEntry, LocksShop, LogsSupplier;

    /**
     * À appeler dans une transaction qui a verrouillé la boutique, droits déjà vérifiés, montant, référence et date
     * déjà contrôlés (positiveAmount, paymentMeans, paymentDate). Sans facture choisie, la date limite la plus ancienne
     * est réglée d'abord. Le reste dû est relu ici : un écran resté ouvert ne paie jamais trop.
     */
    protected function writePayment(
        User $actor,
        Supplier $supplier,
        int $shopId,
        SupplierPaymentSource $source,
        ?CashPlace $place,
        ?CashBucket $bucket,
        int $amount,
        ?string $reference,
        string $paidOn,
        ?string $note,
        ?Purchase $purchase,
        ?string $key,
    ): SupplierPayment {
        $before = SupplierAccount::balance($supplier->id, $shopId);
        $targets = $this->paymentTargets($supplier, $shopId, $purchase);
        $due = (int) $targets->sum('due');
        if ($amount > $due) {
            throw new StockRuleViolation(['amount' => 'Reste à payer : '.fcfa($due).'.']);
        }

        $payment = $this->writeDocument($actor, $supplier, $shopId, $source, $place, $bucket, -$amount, CashMovementType::Fournisseur, "Paiement fournisseur {$supplier->name}", [
            'kind' => SupplierPaymentKind::Paiement,
            'reference' => $reference,
            'paid_on' => $paidOn,
            'note' => $note,
            'idempotency_key' => $key,
        ]);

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
            'bucket' => $bucket?->value, 'amount' => $amount, 'reference' => $reference, 'paid_on' => $paidOn, 'note' => $note,
            'balance_before' => $before, 'balance_after' => $before - $amount,
        ]);

        return $payment;
    }

    /**
     * Le document et, s'il vient de la caisse, sa seule ligne de caisse. $signed : effet sur la caisse
     * (− l'argent sort, + il rentre) ; le document garde le montant positif. Les lignes du compte restent à l'appelant.
     *
     * @param  array<string, mixed>  $attributes  kind, reference, paid_on, note, idempotency_key, cancels_id
     */
    protected function writeDocument(
        User $actor,
        Supplier $supplier,
        int $shopId,
        SupplierPaymentSource $source,
        ?CashPlace $place,
        ?CashBucket $bucket,
        int $signed,
        CashMovementType $type,
        string $reason,
        array $attributes,
    ): SupplierPayment {
        if ($source === SupplierPaymentSource::Caisse && $place === null) {
            throw new StockRuleViolation(['place' => 'Choisissez le tiroir ou le coffre.']);
        }

        $payment = SupplierPayment::create($attributes + [
            'shop_id' => $shopId,
            'supplier_id' => $supplier->id,
            'source' => $source,
            'method' => $bucket?->method(),
            'network' => $bucket?->network(),
            'amount' => abs($signed),
            'user_id' => $actor->id,
        ]);

        if ($source === SupplierPaymentSource::Caisse) {
            Cash::write($shopId, $place, $bucket, $signed, $type, $actor, $payment, mb_substr($reason, 0, 255), $payment->reference);
        }

        return $payment;
    }

    /**
     * Moyen et référence contrôlés. Banque : pas de moyen, référence du virement ou numéro du chèque obligatoire.
     *
     * @return array{?CashBucket, ?string}
     */
    protected function paymentMeans(SupplierPaymentSource $source, ?CashBucket $bucket, ?string $reference): array
    {
        if ($source !== SupplierPaymentSource::Banque) {
            return $bucket
                ? [$bucket, $this->referenceFor($bucket, $reference)]
                : throw new StockRuleViolation(['bucket' => 'Choisissez le moyen de paiement.']);
        }

        $reference = trim((string) $reference);
        if ($reference === '') {
            throw new StockRuleViolation(['reference' => 'Indiquez la référence du virement ou le numéro du chèque.']);
        }

        return [null, mb_substr($reference, 0, 100)];
    }

    /** Un jeton d'une autre boutique est refusé : il ne donne jamais son paiement. */
    protected function paymentWithKey(User $actor, string $key): ?SupplierPayment
    {
        $payment = SupplierPayment::withoutGlobalScopes()->where('idempotency_key', $key)->first();
        if ($payment && ! self::reachesShop($actor, $payment->shop_id)) {
            throw new AuthorizationException;
        }

        return $payment;
    }

    protected function noteFor(?string $note): ?string
    {
        $note = trim((string) $note);
        if (mb_strlen($note) > 255) {
            throw new StockRuleViolation(['note' => 'La note ne doit pas dépasser 255 caractères.']);
        }

        return $note === '' ? null : $note;
    }

    /** Caisse : toujours aujourd'hui. Banque et hors caisse : aujourd'hui par défaut, jamais dans le futur. */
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
