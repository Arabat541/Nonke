<?php

namespace App\Actions\Stock;

use App\Enums\DeviceStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Device;
use App\Models\User;
use App\Support\Imei;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Correction d'une erreur de saisie sur la fiche d'un appareil ni vendu, ni réservé, ni en transit, par le patron seul.
 * Chaque correction va au journal « stock » avec les valeurs avant et après.
 */
class CorrectDevice
{
    public const FIELDS = ['phone_model_id', 'imei', 'condition', 'acquisition_cost', 'storage', 'color'];

    public static function allowed(User $actor, Device $device): bool
    {
        return $actor->isPatron() && ! in_array($device->status, [DeviceStatus::Vendu, DeviceStatus::EnTransit, DeviceStatus::Reserve], true);
    }

    /**
     * @param  array{phone_model_id: int, imei: string, condition: string, acquisition_cost: int, storage?: ?string, color?: ?string}  $data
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

        DB::transaction(function () use ($actor, $device, $data) {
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
        });
    }

    private function plain(mixed $value): mixed
    {
        return $value instanceof \BackedEnum ? $value->value : $value;
    }
}
