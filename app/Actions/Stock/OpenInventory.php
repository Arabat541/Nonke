<?php

namespace App\Actions\Stock;

use App\Enums\InventoryStatus;
use App\Enums\TransferStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Inventory;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Ouvre l'inventaire d'une boutique : un seul à la fois, et seulement si aucun transfert de cette boutique
 * n'est en route (sinon le comptage serait faux d'office).
 */
class OpenInventory
{
    /** Faire, compléter, valider ou annuler un inventaire de cette boutique. */
    public static function allowed(User $actor, int $shopId): bool
    {
        return $actor->isPatron() || ($actor->shop_id === $shopId && $actor->can('inventaires.faire'));
    }

    public function handle(User $actor, int $shopId): Inventory
    {
        if (! self::allowed($actor, $shopId)) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($actor, $shopId) {
            Shop::lockForUpdate()->findOrFail($shopId);

            if (Inventory::withoutGlobalScope('shop')->where('shop_id', $shopId)->where('status', InventoryStatus::Ouvert)->exists()) {
                throw new StockRuleViolation(['shop' => 'Un inventaire est déjà en cours dans cette boutique.']);
            }

            // Un transfert en route ou en attente de règlement changera encore le stock de la boutique.
            $inTransit = StockTransfer::withoutGlobalScopes()->whereIn('status', [TransferStatus::EnTransit, TransferStatus::ARegler])
                ->where(fn ($q) => $q->where('from_shop_id', $shopId)->orWhere('to_shop_id', $shopId))->exists();
            if ($inTransit) {
                throw new StockRuleViolation(['shop' => "Un transfert de cette boutique est en route ou attend son règlement par le patron : terminez-le avant l'inventaire."]);
            }

            return Inventory::create([
                'shop_id' => $shopId,
                'status' => InventoryStatus::Ouvert,
                'opened_by' => $actor->id,
                // Repère sous le verrou de la boutique : les mouvements d'id supérieur ont eu lieu pendant l'inventaire.
                'opened_movement_id' => StockMovement::withoutGlobalScopes()->max('id') ?? 0,
            ]);
        });
    }
}
