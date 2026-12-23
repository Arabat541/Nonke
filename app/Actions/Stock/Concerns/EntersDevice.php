<?php

namespace App\Actions\Stock\Concerns;

use App\Enums\DeviceOrigin;
use App\Enums\DeviceStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\CreditPlan;
use App\Models\Device;
use App\Models\Shop;
use App\Models\User;

/** Entrée d'un appareil : facture fournisseur, remplacement d'un appareil renvoyé, ou reprise en troc (sans facture). */
trait EntersDevice
{
    /**
     * À appeler dans une transaction, avec un IMEI déjà normalisé ; l'appelant écrit le mouvement de stock.
     *
     * @param  array{phone_model_id: int, condition: mixed, acquisition_cost: int, sale_price: ?int, storage: ?string, color: ?string, status?: DeviceStatus, origin?: DeviceOrigin}  $attributes
     * @param  string  $errorKey  champ de l'IMEI à l'écran
     */
    protected function enterDevice(User $actor, int $shopId, ?int $purchaseId, string $imei, array $attributes, string $errorKey): Device
    {
        $device = $this->lockEnterable($actor, $imei, $errorKey);

        $attributes += [
            'status' => DeviceStatus::EnStock,
            'origin' => DeviceOrigin::Achat,
            'repair_cost' => 0,
            'purchase_id' => $purchaseId,
        ];

        if ($device) {
            // Un appareil vendu ou rendu au fournisseur qui revient garde sa ligne : nouveau cycle dans son historique.
            $device->moveToShop($shopId)->fill($attributes)->save();

            return $device;
        }

        return Device::create(['shop_id' => $shopId, 'imei' => $imei, ...$attributes]);
    }

    /** Fiche existante de cet IMEI, verrouillée, si elle peut se rouvrir ; null s'il est inconnu, refus s'il est en stock. */
    protected function lockEnterable(User $actor, string $imei, string $errorKey): ?Device
    {
        // Unique dans tout le réseau : on cherche hors du filtre de boutique.
        $device = Device::withoutGlobalScope('shop')->where('imei', $imei)->lockForUpdate()->first();

        if ($device && ! in_array($device->status, DeviceStatus::reopenable(), true)) {
            $where = $actor->isPatron() ? ' à '.Shop::find($device->shop_id)?->displayName() : '';
            throw new StockRuleViolation([$errorKey => "Cet IMEI est déjà en stock{$where}."]);
        }

        // Vendu à crédit et pas encore soldé : il garantit la dette, dans toutes les boutiques.
        if ($device && $plan = CreditPlan::unpaidOn($device)) {
            $where = $actor->isPatron() ? ' à '.Shop::find($plan->shop_id)?->displayName()." ({$plan->number})" : '';
            throw new StockRuleViolation([$errorKey => "Cet appareil a été vendu à crédit{$where} et n'est pas encore soldé : il ne peut pas être repris."]);
        }

        return $device;
    }
}
