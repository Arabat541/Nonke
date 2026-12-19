<?php

namespace App\Actions\Stock;

use App\Actions\Stock\Concerns\RequiresOpenInventory;
use App\Exceptions\StockRuleViolation;
use App\Models\Device;
use App\Models\Inventory;
use App\Models\InventoryScan;
use App\Support\Imei;

/**
 * Enregistre un IMEI lu pendant le comptage (un doublon est ignoré). Le lien vers l'appareil n'est fait
 * que s'il appartient à la boutique inventoriée : rien ne dit où se trouve un IMEI d'ailleurs.
 */
class RecordInventoryScan
{
    use RequiresOpenInventory;

    public function handle(Inventory $inventory, string $imei): InventoryScan
    {
        $this->ensureOpen($inventory);

        $imei = Imei::normalize($imei);
        if (! Imei::isWellFormed($imei)) {
            throw new StockRuleViolation(['imei' => "L'IMEI doit compter 15 chiffres."]);
        }

        return InventoryScan::firstOrCreate(
            ['inventory_id' => $inventory->id, 'imei' => $imei],
            ['device_id' => Device::withoutGlobalScope('shop')->where('shop_id', $inventory->shop_id)->where('imei', $imei)->value('id')],
        );
    }

    public function remove(Inventory $inventory, string $imei): void
    {
        $this->ensureOpen($inventory);

        InventoryScan::where('inventory_id', $inventory->id)->where('imei', Imei::normalize($imei))->delete();
    }
}
