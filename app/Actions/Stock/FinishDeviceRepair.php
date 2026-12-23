<?php

namespace App\Actions\Stock;

use App\Actions\Cash\Concerns\ChecksCashEntry;
use App\Actions\Cash\Concerns\LocksShop;
use App\Enums\CashBucket;
use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Enums\DeviceStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Device;
use App\Models\DeviceRepair;
use App\Models\User;
use App\Support\Cash;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Fin de réparation d'un appareil « à réparer » (repris en troc, revenu d'un SAV ou refusé par un fournisseur) : il
 * devient « prêt à vendre », le coût s'ajoute à son prix de revient et sort du tiroir ou du coffre. 0 : sans frais.
 * Aucun mouvement de stock : la quantité ne change pas, et un mouvement cacherait une perte à l'inventaire en cours.
 */
class FinishDeviceRepair
{
    use ChecksCashEntry, LocksShop;

    public static function allowed(User $actor, Device $device, ?CashPlace $place = null): bool
    {
        return self::canRepair($actor, $device, $place) && $device->status === DeviceStatus::AReparer;
    }

    private static function canRepair(User $actor, Device $device, ?CashPlace $place): bool
    {
        return $actor->can('reparations.saisir_cout')
            && ($place !== CashPlace::Coffre || $actor->can('caisse.coffre'))
            && self::reachesShop($actor, $device->shop_id);
    }

    /** Un jeton déjà utilisé renvoie la réparation existante sans rien écrire, même si l'appareil n'est plus « à réparer ». */
    public function handle(User $actor, Device $device, mixed $cost, ?CashPlace $place, ?CashBucket $bucket, ?string $reference, ?string $note, string $idempotencyKey): DeviceRepair
    {
        if (! self::canRepair($actor, $device, $place)) {
            throw new AuthorizationException;
        }

        if (! is_numeric($cost) || (int) $cost != $cost || (int) $cost < 0) {
            throw new StockRuleViolation(['cost' => 'Le coût doit être un nombre entier de FCFA, 0 ou plus.']);
        }
        $cost = (int) $cost;
        if ($cost > 0 && (! $place || ! $bucket)) {
            throw new StockRuleViolation(['place' => 'Choisissez le tiroir ou le coffre, et le moyen de paiement.']);
        }
        $reference = $cost > 0 ? $this->referenceFor($bucket, $reference) : null;
        $note = trim((string) $note) ?: null;
        $shopId = $device->shop_id;

        return $this->onceInShopTransaction($shopId, $idempotencyKey,
            fn (string $key) => $this->ownDocument($actor, DeviceRepair::withoutGlobalScopes()->where('idempotency_key', $key)->first()),
            function () use ($actor, $device, $shopId, $cost, $place, $bucket, $reference, $note, $idempotencyKey) {
                $device = Device::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($device->id);
                if ($device->status !== DeviceStatus::AReparer || $device->shop_id !== $shopId) {
                    throw new StockRuleViolation(['device' => "Cet appareil n'est plus « à réparer » dans cette boutique."]);
                }

                $repair = DeviceRepair::create([
                    'shop_id' => $shopId,
                    'device_id' => $device->id,
                    'cost' => $cost,
                    'place' => $cost > 0 ? $place : null,
                    'method' => $cost > 0 ? $bucket->method() : null,
                    'network' => $cost > 0 ? $bucket->network() : null,
                    'reference' => $reference,
                    'note' => $note,
                    'user_id' => $actor->id,
                    'idempotency_key' => $idempotencyKey,
                ]);
                if ($cost > 0) {
                    Cash::write($shopId, $place, $bucket, -$cost, CashMovementType::Reparation, $actor, $repair, "IMEI {$device->imei}", $reference);
                }

                $before = ['status' => $device->status->value, 'repair_cost' => $device->repair_cost];
                $device->status = DeviceStatus::PretAVendre;
                $device->repair_cost += $cost;
                $device->save();

                activity('stock')->performedOn($device)->causedBy($actor)
                    ->withProperties([
                        'old' => $before,
                        'attributes' => ['status' => $device->status->value, 'repair_cost' => $device->repair_cost] + ($note ? ['note' => $note] : []),
                    ])
                    ->tap(fn ($activity) => $activity->shop_id = $shopId)
                    ->log('Réparation terminée');

                return $repair;
            });
    }
}
