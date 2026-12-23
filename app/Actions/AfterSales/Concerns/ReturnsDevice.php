<?php

namespace App\Actions\AfterSales\Concerns;

use App\Enums\DeviceCondition;
use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Exceptions\StockRuleViolation;
use App\Models\AfterSale;
use App\Models\Device;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\User;

/** Retour en stock de l'appareil d'un SAV (échange, remboursement). À appeler sous les verrous boutique et SAV. */
trait ReturnsDevice
{
    /** Verrouille l'appareil rendu (premier appareil de l'ordre des verrous) ; il doit être encore vendu. */
    protected function lockReturnedDevice(AfterSale $afterSale): Device
    {
        $device = Device::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($afterSale->device_id);
        if ($device->status !== DeviceStatus::Vendu) {
            throw new StockRuleViolation(['after_sale' => "L'appareil de ce SAV n'est plus vendu : il ne peut pas être repris."]);
        }

        return $device;
    }

    /**
     * L'appareil revient « à réparer », en occasion (il a été vendu et utilisé), sans prix de vente (à refixer) ;
     * son prix de revient ne change pas. Mouvement `sav` +1. Renvoie l'avant/après pour le journal.
     *
     * @return array<string, mixed>
     */
    protected function takeBack(User $actor, AfterSale $afterSale, Device $device): array
    {
        $before = ['status_before' => $device->status->value, 'condition_before' => $device->condition->value, 'sale_price_before' => $device->sale_price];

        $device->status = DeviceStatus::AReparer;
        $device->condition = DeviceCondition::Occasion;
        $device->sale_price = null;
        // Prix effacé par le retour, pas fixé à la main : tracé dans le journal du SAV, pas dans le journal « prix ».
        $device->disableLogging();
        $device->save();
        $device->enableLogging();

        StockMovement::create([
            'shop_id' => $afterSale->shop_id,
            'item_type' => $device->getMorphClass(),
            'item_id' => $device->id,
            'type' => MovementType::Sav,
            'quantity' => 1,
            'unit_cost' => $device->costPrice(),
            'reason' => "Retour SAV n° {$afterSale->number}",
            'document_type' => $afterSale->getMorphClass(),
            'document_id' => $afterSale->id,
            'user_id' => $actor->id,
        ]);

        return ['imei' => $device->imei] + $before + [
            'status_after' => $device->status->value, 'condition_after' => $device->condition->value, 'sale_price_after' => null,
        ];
    }

    /** La ligne de vente est marquée au premier retour seulement (pour un remplaçant, elle l'est déjà). */
    protected function markLineReturned(AfterSale $afterSale): void
    {
        $item = SaleItem::lockForUpdate()->findOrFail($afterSale->sale_item_id);
        if ($item->returned_at === null) {
            $item->returned_at = now();
            $item->after_sale_id = $afterSale->id;
            $item->save();
        }
    }
}
