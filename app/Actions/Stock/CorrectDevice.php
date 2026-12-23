<?php

namespace App\Actions\Stock;

use App\Actions\Cash\Concerns\LocksShop;
use App\Actions\Suppliers\Concerns\WritesSupplierCorrection;
use App\Enums\DeviceOrigin;
use App\Enums\DeviceStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Device;
use App\Models\Purchase;
use App\Models\User;
use App\Support\Imei;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Correction d'une erreur de saisie sur la fiche d'un appareil ni vendu, ni réservé, ni en transit, ni renvoyé au fournisseur, par le patron seul.
 * Chaque correction va au journal « stock » avec les valeurs avant et après. Un prix d'achat corrigé change aussi la dette
 * de la facture de l'appareil, dans le compte de la boutique qui l'a acheté (`purchases.total` reste figé).
 */
class CorrectDevice
{
    use LocksShop, WritesSupplierCorrection;

    public const FIELDS = ['phone_model_id', 'imei', 'condition', 'acquisition_cost', 'repair_cost', 'storage', 'color'];

    public static function allowed(User $actor, Device $device): bool
    {
        return $actor->isPatron() && ! in_array($device->status, [
            DeviceStatus::Vendu, DeviceStatus::EnTransit, DeviceStatus::Reserve, DeviceStatus::RetourFournisseur, DeviceStatus::Rendu, DeviceStatus::RenduClient,
        ], true);
    }

    /**
     * @param  array{phone_model_id: int, imei: string, condition: string, acquisition_cost: int, repair_cost?: int, storage?: ?string, color?: ?string}  $data
     */
    public function handle(User $actor, Device $device, array $data): void
    {
        if (! self::allowed($actor, $device)) {
            throw new AuthorizationException;
        }

        $data['imei'] = Imei::normalize((string) $data['imei']);
        if (! Imei::isWellFormed($data['imei'])) {
            throw new StockRuleViolation(['imei' => "L'IMEI doit compter 15 chiffres."]);
        }

        // Lue ici pour savoir quoi verrouiller, relue sous les verrous.
        $seen = Device::withoutGlobalScope('shop')->findOrFail($device->id);
        $purchase = $seen->origin === DeviceOrigin::Achat ? $seen->purchase()->withoutGlobalScope('shop')->first() : null;

        DB::transaction(function () use ($actor, $seen, $purchase, $data) {
            $this->lockShops($seen->shop_id, $purchase->shop_id ?? $seen->shop_id);
            if ($purchase) {
                $purchase = Purchase::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($purchase->id);
            }
            $device = Device::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($seen->id);
            if (! self::allowed($actor, $device) || $device->shop_id !== $seen->shop_id || $device->purchase_id !== $seen->purchase_id) {
                throw new StockRuleViolation(['imei' => "Cet appareil vient de changer d'état. Rechargez sa fiche."]);
            }

            $taken = Device::withoutGlobalScope('shop')->where('imei', $data['imei'])
                ->whereKeyNot($device->id)->lockForUpdate()->exists();
            if ($taken) {
                throw new StockRuleViolation(['imei' => 'Cet IMEI est déjà utilisé par un autre appareil.']);
            }

            $device->fill(array_intersect_key($data, array_flip(self::FIELDS)));
            $dirty = array_keys($device->getDirty());
            if ($dirty === []) {
                return;
            }

            $old = [];
            $new = [];
            foreach ($dirty as $field) {
                $old[$field] = $this->plain($device->getOriginal($field));
                $new[$field] = $this->plain($device->getAttribute($field));
            }

            $device->save();

            activity('stock')
                ->performedOn($device)
                ->causedBy($actor)
                ->withProperties(['old' => $old, 'attributes' => $new])
                ->tap(fn ($activity) => $activity->shop_id = $device->shop_id)
                ->log('Fiche corrigée');

            $difference = in_array('acquisition_cost', $dirty, true) ? $new['acquisition_cost'] - $old['acquisition_cost'] : 0;
            if ($difference !== 0 && $purchase?->supplier_id !== null) {
                $this->writeCorrection($actor, $purchase, $difference, "Prix d'achat corrigé, IMEI {$device->imei}", field: 'acquisition_cost');
            }
        });
    }

    private function plain(mixed $value): mixed
    {
        return $value instanceof \BackedEnum ? $value->value : $value;
    }
}
