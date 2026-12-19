<?php

namespace App\Actions\Stock;

use App\Actions\Stock\Concerns\RequiresOpenInventory;
use App\Enums\DeviceStatus;
use App\Enums\InventoryStatus;
use App\Enums\MovementType;
use App\Exceptions\StockRuleViolation;
use App\Models\Device;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Valide un inventaire : chaque écart devient un mouvement de stock (perte, ajustement) avec son motif,
 * le résultat est figé dans inventory_lines, avec les accessoires sous leur seuil à ce moment.
 * Ce qui a été vendu ou rendu depuis le comptage (`moved`) est ajouté au compté : seul le vrai écart est ajusté.
 */
class ValidateInventory
{
    use RequiresOpenInventory;

    public function handle(User $actor, Inventory $inventory): Inventory
    {
        if (! OpenInventory::allowed($actor, $inventory->shop_id)) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($actor, $inventory) {
            // Boutique d'abord, comme les ventes : aucune vente ne passe entre le calcul de `moved` et l'ajustement.
            Shop::whereKey($inventory->shop_id)->lockForUpdate()->first();
            $inventory = Inventory::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($inventory->id);
            $this->ensureOpen($inventory);

            $lines = app(ReviewInventory::class)->handle($inventory);

            $recount = [];
            foreach ($lines as $line) {
                if ($line['outcome'] === 'a_recompter') {
                    $recount["counts.{$line['accessory_id']}"] = "Le comptage de « {$line['label']} » est inférieur aux ventes faites depuis le comptage : recomptez cet article.";
                }
            }
            if ($recount) {
                throw new StockRuleViolation($recount);
            }

            $missingReasons = [];
            foreach ($lines as $line) {
                if ($line['outcome'] === 'ajuste' && $line['reason'] === null) {
                    $missingReasons["reasons.{$line['accessory_id']}"] = "Motif obligatoire pour l'écart sur « {$line['label']} ».";
                }
            }
            if ($missingReasons) {
                throw new StockRuleViolation($missingReasons);
            }

            $trace = 'Inventaire du '.now()->format('d/m/Y');

            foreach ($lines as $line) {
                match ($line['outcome']) {
                    'perdu' => $this->setDeviceStatus($actor, $inventory, $line, DeviceStatus::Perdu, MovementType::Perte, $trace),
                    'retrouve' => $this->setDeviceStatus($actor, $inventory, $line, DeviceStatus::EnStock, MovementType::Ajustement, $trace.' : retrouvé'),
                    'ajuste' => $this->adjustAccessory($actor, $inventory, $line),
                    default => null,
                };

                $inventory->lines()->create([
                    'item_type' => in_array($line['item_type'], ['device', 'product'], true) ? $line['item_type'] : null,
                    'item_id' => in_array($line['item_type'], ['device', 'product'], true) ? $line['item_id'] : null,
                    'label' => mb_substr($line['label'], 0, 160),
                    'imei' => $line['imei'],
                    'expected' => $line['expected'],
                    'counted' => $line['counted'],
                    'moved' => $line['moved'],
                    'difference' => $line['difference'],
                    'outcome' => $line['outcome'],
                    'reason' => $line['reason'],
                    'unit_cost' => $line['unit_cost'],
                ]);
            }

            $inventory->update([
                'status' => InventoryStatus::Valide,
                'validated_by' => $actor->id,
                'validated_at' => now(),
                'below_threshold' => $this->belowThreshold($inventory->shop_id),
            ]);

            $gaps = collect($lines)->where('outcome', '!=', 'ok')->countBy('outcome')->all();
            activity('inventaire')
                ->performedOn($inventory)
                ->causedBy($actor)
                ->withProperties(['gaps' => $gaps])
                ->tap(fn ($activity) => $activity->shop_id = $inventory->shop_id)
                ->log('Inventaire validé');

            return $inventory;
        });
    }

    private function setDeviceStatus(User $actor, Inventory $inventory, array $line, DeviceStatus $status, MovementType $type, string $reason): void
    {
        $device = Device::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($line['item_id']);
        $device->status = $status;
        $device->save();

        $this->movement($actor, $inventory, 'device', $device->id, $type, 0, $device->costPrice(), $reason);
    }

    private function adjustAccessory(User $actor, Inventory $inventory, array $line): void
    {
        if ($line['item_type'] === 'product') {
            $product = Product::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($line['item_id']);
        } else {
            $product = Product::withoutGlobalScope('shop')->where('shop_id', $inventory->shop_id)
                ->where('accessory_id', $line['accessory_id'])->lockForUpdate()->first()
                ?? Product::create(['shop_id' => $inventory->shop_id, 'accessory_id' => $line['accessory_id']]);
        }

        // Écart recalculé sous verrou (moved relu sous le verrou de la boutique) : compté + vendu / rendu depuis − stock.
        $difference = $line['counted'] + $line['moved'] - $product->quantity;
        if ($difference === 0) {
            return;
        }

        $product->quantity += $difference;
        $product->save();

        $this->movement($actor, $inventory, 'product', $product->id, MovementType::Ajustement, $difference, $product->average_cost, $line['reason']);
    }

    private function movement(User $actor, Inventory $inventory, string $itemType, int $itemId, MovementType $type, int $quantity, int $unitCost, ?string $reason): void
    {
        StockMovement::create([
            'shop_id' => $inventory->shop_id,
            'item_type' => $itemType,
            'item_id' => $itemId,
            'type' => $type,
            'quantity' => $quantity,
            'unit_cost' => $unitCost,
            'reason' => $reason,
            'document_type' => $inventory->getMorphClass(),
            'document_id' => $inventory->id,
            'user_id' => $actor->id,
        ]);
    }

    /** @return list<array{accessory: string, quantity: int, threshold: int}> */
    private function belowThreshold(int $shopId): array
    {
        return Product::withoutGlobalScope('shop')->with('accessory')
            ->where('shop_id', $shopId)->where('alert_threshold', '>', 0)->whereColumn('quantity', '<=', 'alert_threshold')
            ->get()->sortBy('accessory.name')
            ->map(fn (Product $p) => ['accessory' => $p->accessory->name, 'quantity' => $p->quantity, 'threshold' => $p->alert_threshold])
            ->values()->all();
    }
}
