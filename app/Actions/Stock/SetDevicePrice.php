<?php

namespace App\Actions\Stock;

use App\Enums\DeviceStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Device;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Fixe le prix de vente d'un appareil. Neuf : le patron seul. Occasion : droit « fixer les prix ».
 * Le journal « prix » garde l'ancien et le nouveau prix (LogsActivity sur Device).
 */
class SetDevicePrice
{
    public static function allowed(User $actor, Device $device): bool
    {
        if (in_array($device->status, [DeviceStatus::Vendu, DeviceStatus::RetourFournisseur, DeviceStatus::Rendu, DeviceStatus::RenduClient], true)) {
            return false;
        }

        return $device->isNew() ? $actor->isPatron() : $actor->can('prix.fixer_occasion');
    }

    public function handle(User $actor, Device $device, int $price, bool $confirmedBelowCost): void
    {
        if (! self::allowed($actor, $device)) {
            throw new AuthorizationException;
        }

        if ($price < $device->costPrice() && ! $confirmedBelowCost) {
            throw new StockRuleViolation(['sale_price' => "Ce prix est inférieur au prix de revient. Confirmez pour l'enregistrer."]);
        }

        $device->update(['sale_price' => $price]);
    }
}
