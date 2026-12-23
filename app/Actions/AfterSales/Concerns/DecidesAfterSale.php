<?php

namespace App\Actions\AfterSales\Concerns;

use App\Enums\AfterSaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\AfterSale;
use App\Models\Shop;
use App\Models\User;

/**
 * Socle des décisions de SAV. Ordre des verrous : boutique, puis SAV (statut relu frais), puis appareils.
 * Un SAV qui n'est plus dans le statut attendu (double envoi, objet périmé) est refusé sans rien écrire.
 */
trait DecidesAfterSale
{
    /** `sav.valider`, dans la boutique du SAV (ou patron). */
    protected static function canDecide(User $actor, AfterSale $afterSale): bool
    {
        return $actor->can('sav.valider') && ($actor->isPatron() || $actor->shop_id === $afterSale->shop_id);
    }

    /** À appeler en premier dans la transaction. */
    protected function lockAfterSale(AfterSale $afterSale, AfterSaleStatus $expected): AfterSale
    {
        Shop::whereKey($afterSale->shop_id)->lockForUpdate()->firstOrFail();

        $locked = AfterSale::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($afterSale->id);
        if ($locked->status !== $expected) {
            throw new StockRuleViolation(['after_sale' => 'Ce SAV est déjà traité.']);
        }

        return $locked;
    }

    protected function logAfterSale(User $actor, AfterSale $afterSale, string $description, array $properties = []): void
    {
        activity('sav')
            ->performedOn($afterSale)
            ->causedBy($actor)
            ->withProperties(['number' => $afterSale->number] + $properties)
            ->tap(fn ($activity) => $activity->shop_id = $afterSale->shop_id)
            ->log($description);
    }
}
