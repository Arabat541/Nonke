<?php

namespace App\Actions\Stock;

use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Exceptions\StockRuleViolation;
use App\Models\Device;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Le patron déclare retrouvé un appareil perdu : il repasse « en stock », avec un mouvement d'ajustement
 * (quantité 0, le motif sert de trace) et une ligne au journal « stock ».
 */
class MarkDeviceFound
{
    public static function allowed(User $actor, Device $device): bool
    {
        return $actor->isPatron() && $device->status === DeviceStatus::Perdu;
    }

    public function handle(User $actor, Device $device, string $reason): void
    {
        if (! $actor->isPatron()) {
            throw new AuthorizationException;
        }

        DB::transaction(function () use ($actor, $device, $reason) {
            $device = Device::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($device->id);
            if ($device->status !== DeviceStatus::Perdu) {
                throw new StockRuleViolation(['reason' => "Cet appareil n'est pas déclaré perdu."]);
            }

            $device->status = DeviceStatus::EnStock;
            $device->save();

            StockMovement::create([
                'shop_id' => $device->shop_id,
                'item_type' => $device->getMorphClass(),
                'item_id' => $device->id,
                'type' => MovementType::Ajustement,
                'quantity' => 0,
                'unit_cost' => 0,
                'reason' => $reason,
                'user_id' => $actor->id,
            ]);

            activity('stock')
                ->performedOn($device)
                ->causedBy($actor)
                ->withProperties(['old' => ['status' => DeviceStatus::Perdu->value], 'attributes' => ['status' => DeviceStatus::EnStock->value], 'reason' => $reason])
                ->tap(fn ($activity) => $activity->shop_id = $device->shop_id)
                ->log('Appareil retrouvé');
        });
    }
}
