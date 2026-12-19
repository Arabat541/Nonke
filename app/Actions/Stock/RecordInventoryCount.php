<?php

namespace App\Actions\Stock;

use App\Actions\Stock\Concerns\RequiresOpenInventory;
use App\Models\Inventory;
use App\Models\InventoryCount;
use App\Models\Shop;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;

/**
 * Enregistre (ou corrige) la quantité comptée d'un accessoire du catalogue et le motif d'un éventuel écart.
 * À chaque nouvelle quantité, le repère `movement_mark` (plus grand id de mouvement) est reposé : la validation
 * ajoute au compté ce qui a bougé depuis. Changer seulement le motif ne le bouge pas, sauf recomptage explicite (`$forceMark`) : un recomptage honnête
 * peut donner le même nombre.
 */
class RecordInventoryCount
{
    use RequiresOpenInventory;

    public function handle(Inventory $inventory, int $accessoryId, int $counted, ?string $reason, bool $forceMark = false): InventoryCount
    {
        $counted = max(0, $counted);
        $reason = trim((string) $reason);

        return DB::transaction(function () use ($inventory, $accessoryId, $counted, $reason, $forceMark) {
            // Verrou de la boutique, comme les ventes : aucune vente en cours n'écrit un mouvement sous le repère.
            Shop::whereKey($inventory->shop_id)->lockForUpdate()->first();
            Inventory::withoutGlobalScope('shop')->whereKey($inventory->id)->lockForUpdate()->first();
            $this->ensureOpen($inventory);

            $count = InventoryCount::firstOrNew(['inventory_id' => $inventory->id, 'accessory_id' => $accessoryId]);
            if ($forceMark || ! $count->exists || $count->counted_quantity !== $counted) {
                $count->movement_mark = StockMovement::withoutGlobalScopes()->max('id') ?? 0;
            }
            $count->counted_quantity = $counted;
            $count->reason = $reason === '' ? null : mb_substr($reason, 0, 255);
            $count->save();

            return $count;
        });
    }
}
