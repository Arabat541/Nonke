<?php

namespace App\Actions\Stock;

use App\Actions\Stock\Concerns\RequiresOpenInventory;
use App\Enums\InventoryStatus;
use App\Models\Inventory;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** Abandonne un inventaire ouvert : le comptage est gardé pour mémoire, le stock ne change pas. */
class CancelInventory
{
    use RequiresOpenInventory;

    public function handle(User $actor, Inventory $inventory): void
    {
        if (! OpenInventory::allowed($actor, $inventory->shop_id)) {
            throw new AuthorizationException;
        }

        DB::transaction(function () use ($inventory) {
            $inventory = Inventory::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($inventory->id);
            $this->ensureOpen($inventory);
            $inventory->update(['status' => InventoryStatus::Annule]);
        });
    }
}
