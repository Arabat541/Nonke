<?php

namespace App\Actions\TradeIns\Concerns;

use App\Actions\Stock\Concerns\EntersDevice;
use App\Enums\DeviceCondition;
use App\Enums\DeviceOrigin;
use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Exceptions\StockRuleViolation;
use App\Models\Device;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;

/**
 * Entrée et retour au client de l'ancien téléphone d'un troc. À appeler sous les verrous de la boutique et de la
 * vente ; $key est le champ qui porte un refus.
 */
trait MovesTradedDevice
{
    use EntersDevice;

    /** Refuse un IMEI déjà en stock quelque part ou sous SAV ; renvoie sa fiche verrouillée s'il est déjà connu. */
    protected function ensureTradable(User $actor, string $imei, string $key): ?Device
    {
        $device = $this->lockEnterable($actor, $imei, $key);

        if ($device?->openAfterSale()) {
            throw new StockRuleViolation([$key => 'Un SAV est en cours sur ce téléphone : terminez-le avant de le reprendre.']);
        }

        return $device;
    }

    /** Prix de reprise possible : 0 ou plus, sans argent à rendre, et `remises.accorder` pour dépasser le prix suggéré. */
    protected function ensurePrice(User $actor, int $final, int $suggested, int $salePrice, string $key): void
    {
        if ($final < 0) {
            throw new StockRuleViolation([$key => 'Le prix de reprise doit être un nombre entier de FCFA, 0 ou plus.']);
        }
        if ($final > $salePrice) {
            throw new StockRuleViolation([$key => "La boutique ne rend pas d'argent : le prix de reprise ne peut pas dépasser ".fcfa($salePrice).', le prix du téléphone voulu.']);
        }
        if ($final > $suggested && ! $actor->can('remises.accorder')) {
            throw new StockRuleViolation([$key => "Vous n'avez pas le droit de dépasser le prix suggéré (".fcfa($suggested).').']);
        }
    }

    /** L'ancien téléphone entre « à réparer », en occasion, sans prix ; son coût est le prix de reprise. */
    protected function enterTraded(User $actor, Sale $sale, string $key): void
    {
        $trade = $sale->tradeIn;
        $known = $this->ensureTradable($actor, $trade->imei, $key);
        // Vendu par cette même boutique avant le troc : rendu au client, il redeviendra vendu, avec sa garantie.
        $soldHere = $known?->status === DeviceStatus::Vendu && $known->shop_id === $sale->shop_id;

        $device = $this->enterDevice($actor, $sale->shop_id, null, $trade->imei, [
            'phone_model_id' => $trade->phone_model_id,
            'condition' => DeviceCondition::Occasion,
            'status' => DeviceStatus::AReparer,
            'origin' => DeviceOrigin::Troc,
            'acquisition_cost' => $trade->final_price,
            'sale_price' => null,
            'storage' => $trade->storage,
            'color' => $trade->color,
        ], $key);

        $trade->device_id = $device->id;
        $trade->previous_status = $soldHere ? DeviceStatus::Vendu : null;
        $trade->save();

        $this->tradedMovement($actor, $sale, $device, MovementType::Troc, 1, null);
    }

    /** L'ancien téléphone repart chez le client (annulation, SAV) ; refusé s'il n'est plus en boutique. */
    protected function giveBackTraded(User $actor, Sale $sale, string $key, string $reason): Device
    {
        $trade = $sale->tradeIn;
        Device::withoutGlobalScope('shop')->whereKey($trade->device_id)->lockForUpdate()->first();

        $device = $trade->returnableDevice();
        if (! $device) {
            throw new StockRuleViolation([$key => "L'ancien téléphone du client n'est plus en boutique : aucun argent n'est rendu, donnez-lui un autre téléphone."]);
        }

        $device->status = $trade->previous_status ?? DeviceStatus::RenduClient;
        $device->save();
        $trade->returned_at = now();
        $trade->save();

        $this->tradedMovement($actor, $sale, $device, MovementType::TrocRendu, -1, $reason);

        return $device;
    }

    private function tradedMovement(User $actor, Sale $sale, Device $device, MovementType $type, int $quantity, ?string $reason): void
    {
        StockMovement::create([
            'shop_id' => $sale->shop_id,
            'item_type' => $device->getMorphClass(),
            'item_id' => $device->id,
            'type' => $type,
            'quantity' => $quantity,
            'unit_cost' => $device->costPrice(),
            'reason' => $reason,
            'document_type' => $sale->getMorphClass(),
            'document_id' => $sale->id,
            'user_id' => $actor->id,
        ]);
    }
}
