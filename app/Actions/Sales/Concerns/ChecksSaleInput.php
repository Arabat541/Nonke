<?php

namespace App\Actions\Sales\Concerns;

use App\Enums\DeviceStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Customer;
use App\Models\Device;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/** Contrôles communs à la vente et au troc : jeton, client, appareil à vendre, nombres entiers. L'action a sa méthode allowed(). */
trait ChecksSaleInput
{
    /** Entier ≥ 0 exigé par l'action elle-même : les chaînes non entières, décimales et négatifs sont refusés. */
    protected function wholeNumber(mixed $value, string $field, string $message): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (is_string($value) ? ! preg_match('/^\d+$/', trim($value)) : ! is_int($value) || $value < 0) {
            throw new StockRuleViolation([$field => $message]);
        }

        return (int) $value;
    }

    /** Un jeton d'une autre boutique est refusé : il ne donne jamais sa vente. */
    protected function replayed(User $actor, string $key): ?Sale
    {
        $sale = $this->existing($key);
        if ($sale && ! self::allowed($actor, $sale->shop_id)) {
            throw new AuthorizationException;
        }

        return $sale;
    }

    protected function existing(string $key): ?Sale
    {
        return Sale::withoutGlobalScopes()->where('idempotency_key', $key)->first();
    }

    protected function checkCustomer(mixed $customerId, bool $hasDevice): ?int
    {
        if ($customerId === null || $customerId === '') {
            if ($hasDevice) {
                throw new StockRuleViolation(['customer_id' => 'Choisissez le client : il est obligatoire pour la vente d\'un appareil.']);
            }

            return null;
        }

        $customer = Customer::find((int) $customerId);
        if (! $customer || $customer->isArchived()) {
            throw new StockRuleViolation(['customer_id' => 'Ce client est introuvable ou archivé.']);
        }

        return $customer->id;
    }

    /** Appareil vendable de la boutique, verrouillé, prêt à devenir une ligne de vente ; refus sur le champ $key. */
    protected function deviceLine(int $shopId, string $imei, string $key): array
    {
        $device = Device::withoutGlobalScope('shop')
            ->where('shop_id', $shopId)->where('imei', $imei)->lockForUpdate()->first();

        if (! $device) {
            throw new StockRuleViolation([$key => 'IMEI introuvable dans le stock de cette boutique.']);
        }
        if (! in_array($device->status, DeviceStatus::sellable(), true)) {
            throw new StockRuleViolation([$key => 'Cet appareil est « '.$device->status->label().' » : il ne peut pas être vendu.']);
        }
        if ($device->sale_price === null) {
            throw new StockRuleViolation([$key => $device->isNew()
                ? 'Prix à enregistrer par le patron avant la vente.'
                : 'Prix de vente à enregistrer avant la vente.']);
        }

        $device->loadMissing('phoneModel');

        return [
            'model' => $device,
            'quantity' => 1,
            'unit_price' => $device->sale_price,
            'unit_cost' => $device->costPrice(),
            'previous_status' => $device->status,
            'label' => trim($device->phoneModel->label().' '.$device->storage).' · IMEI '.$device->imei,
        ];
    }
}
