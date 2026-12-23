<?php

namespace App\Actions\Suppliers\Concerns;

use App\Exceptions\StockRuleViolation;
use App\Models\Supplier;

trait LocksSupplier
{
    /**
     * Verrou partagé, après la boutique : l'archivage (verrou exclusif) attend cette facture ou ce retour, ou l'action voit
     * la fiche archivée.
     */
    protected function activeSupplier(int $id): Supplier
    {
        return Supplier::active()->whereKey($id)->sharedLock()->first()
            ?? throw new StockRuleViolation(['supplier_id' => 'Ce fournisseur est archivé ou introuvable.']);
    }
}
