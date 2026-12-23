<?php

namespace App\Actions\Suppliers\Concerns;

use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Models\Device;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\StockMovement;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnLine;
use App\Models\User;

/** Stock d'un retour fournisseur. À appeler dans une transaction qui a verrouillé les boutiques, puis le retour. */
trait WritesReturnStock
{
    /** Mouvement de la ligne, ou de l'appareil qui la remplace, dans la boutique qui renvoie. */
    protected function returnMovement(User $actor, SupplierReturn $return, SupplierReturnLine $line, MovementType $type, int $quantity, ?string $reason = null, ?Device $replacement = null): void
    {
        StockMovement::create([
            'shop_id' => $return->shop_id,
            'item_type' => $line->item_type,
            'item_id' => $replacement->id ?? $line->item_id,
            'type' => $type,
            'quantity' => $quantity,
            'unit_cost' => $replacement->acquisition_cost ?? $line->stock_cost,
            'reason' => $reason,
            'document_type' => $return->getMorphClass(),
            'document_id' => $return->id,
            'user_id' => $actor->id,
        ]);
    }

    /**
     * Remet la ligne en stock : l'appareil prend ce statut, l'accessoire retrouve sa quantité ($status null) sans que son
     * coût moyen change.
     */
    protected function backInStock(User $actor, SupplierReturn $return, SupplierReturnLine $line, ?DeviceStatus $status, ?string $reason,
        MovementType $type = MovementType::RetourFournisseur): void
    {
        if ($line->isDevice()) {
            $device = Device::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($line->item_id);
            $device->status = $status;
            $device->save();
        } else {
            $product = Product::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($line->item_id);
            $product->quantity += $line->quantity;
            $product->save();
        }

        $this->returnMovement($actor, $return, $line, $type, $line->quantity, $reason);
    }

    /**
     * Boutiques à verrouiller : celle du retour, et celles dont le compte est concerné (boutiques des factures).
     *
     * @param  iterable<int>  $purchaseIds
     * @return list<int>
     */
    protected function shopsToLock(int $shopId, iterable $purchaseIds): array
    {
        return [$shopId, ...Purchase::withoutGlobalScope('shop')->whereKey($purchaseIds)->pluck('shop_id')->all()];
    }
}
