<?php

namespace App\Actions\Stock\Concerns;

use App\Enums\InventoryStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Inventory;

trait RequiresOpenInventory
{
    protected function ensureOpen(Inventory $inventory): void
    {
        // Statut relu en base : l'objet reçu peut dater d'avant une validation ou une annulation.
        $status = Inventory::withoutGlobalScope('shop')->whereKey($inventory->id)->first(['id', 'status'])?->status;

        if ($status !== InventoryStatus::Ouvert) {
            throw new StockRuleViolation(['inventory' => 'Cet inventaire est clos : il ne peut plus changer.']);
        }
    }
}
