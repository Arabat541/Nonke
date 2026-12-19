<?php

namespace App\Actions\Stock;

use App\Actions\Stock\Concerns\RequiresOpenInventory;
use App\Models\Inventory;
use App\Models\InventoryCount;

/** Enregistre (ou corrige) la quantité comptée d'un accessoire du catalogue et le motif d'un éventuel écart. */
class RecordInventoryCount
{
    use RequiresOpenInventory;

    public function handle(Inventory $inventory, int $accessoryId, int $counted, ?string $reason): InventoryCount
    {
        $this->ensureOpen($inventory);

        $reason = trim((string) $reason);

        return InventoryCount::updateOrCreate(
            ['inventory_id' => $inventory->id, 'accessory_id' => $accessoryId],
            ['counted_quantity' => max(0, $counted), 'reason' => $reason === '' ? null : mb_substr($reason, 0, 255)],
        );
    }
}
