<?php

namespace App\Support;

use App\Enums\InventoryStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Inventory;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * Pendant un inventaire ouvert, le stock de la boutique ne bouge pas : ni transfert (envoi, réception)
 * ni facture fournisseur. La boutique n'est nommée qu'au patron ou à quelqu'un de cette boutique.
 */
class InventoryGuard
{
    /**
     * À appeler dans la transaction de l'action : verrouille les boutiques (dans l'ordre des id, comme
     * OpenInventory qui verrouille sa boutique) puis vérifie. Un inventaire ne peut donc pas s'ouvrir
     * entre la vérification et l'écriture du stock.
     */
    public static function lockAndEnsure(int ...$shopIds): void
    {
        $ids = array_values(array_unique($shopIds));
        sort($ids);
        Shop::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();

        self::ensureNoOpenInventory(...$ids);
    }

    public static function ensureNoOpenInventory(int ...$shopIds): void
    {
        foreach ($shopIds as $shopId) {
            $open = Inventory::withoutGlobalScope('shop')
                ->where('shop_id', $shopId)->where('status', InventoryStatus::Ouvert)->exists();

            if ($open) {
                $user = Auth::user();
                $named = $user instanceof User && ($user->isPatron() || $user->shop_id === $shopId);
                $where = $named ? 'dans la boutique '.Shop::find($shopId)?->displayName() : "dans l'autre boutique";

                throw new StockRuleViolation(['shop' => "Un inventaire est en cours {$where} : son stock ne peut pas bouger avant la fin du comptage."]);
            }
        }
    }
}
