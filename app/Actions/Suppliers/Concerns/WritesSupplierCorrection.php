<?php

namespace App\Actions\Suppliers\Concerns;

use App\Enums\SupplierEntryType;
use App\Exceptions\StockRuleViolation;
use App\Models\Purchase;
use App\Models\SupplierLedgerEntry;
use App\Models\User;
use App\Support\SupplierAccount;

/** Ligne `correction` sur une facture : compte corrigé à la main, ou prix d'achat d'un appareil corrigé. */
trait WritesSupplierCorrection
{
    use LogsSupplier;

    /**
     * À appeler dans une transaction qui a verrouillé la boutique de la facture, puis la facture. Une facture ne vaut
     * jamais moins de 0 (total facturé + corrections) ; le refus porte sur $field, le champ saisi à l'écran.
     */
    protected function writeCorrection(User $actor, Purchase $purchase, int $amount, string $reason, ?string $key = null, string $field = 'amount'): SupplierLedgerEntry
    {
        if ($amount < 0 && $purchase->total + $purchase->corrections() + $amount < 0) {
            throw new StockRuleViolation([$field => 'La correction dépasse le montant de la facture.']);
        }

        $before = SupplierAccount::balance($purchase->supplier_id, $purchase->shop_id);

        $entry = SupplierAccount::charge($purchase, SupplierEntryType::Correction, $amount, $purchase, $actor, $reason, $key);

        $this->logSupplier($actor, $purchase, 'Compte corrigé', [
            'supplier' => $purchase->supplierRecord->name, 'invoice_number' => $purchase->displayNumber(),
            'amount' => $amount, 'reason' => $reason,
            'balance_before' => $before, 'balance_after' => $before + $amount,
        ]);

        return $entry;
    }
}
