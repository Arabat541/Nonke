<?php

namespace App\Actions\Stock\Concerns;

use App\Enums\MovementType;
use App\Models\Device;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\User;

/**
 * Écritures communes aux actions de transfert (annulation, réception, règlement).
 * À appeler dans une transaction.
 */
trait WritesTransferStock
{
    /** Remet dans la boutique d'envoi un appareil ou une quantité d'accessoire (annulation, retour). */
    protected function returnToSender(User $actor, StockTransfer $transfer, StockTransferItem $item, int $quantity): void
    {
        if ($quantity <= 0) {
            return;
        }

        if ($item->isDevice()) {
            $device = Device::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($item->item_id);
            $device->status = $item->previous_status;
            $device->save();
        } else {
            $product = Product::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($item->item_id);
            $product->quantity += $quantity;
            $product->save();
        }

        $this->transferMovement($actor, $transfer, $transfer->from_shop_id, $item->item_type, $item->item_id,
            MovementType::TransfertRetour, $quantity, $item->unit_cost);
    }

    protected function transferMovement(User $actor, StockTransfer $transfer, int $shopId, string $itemType, int $itemId,
        MovementType $type, int $quantity, int $unitCost, ?string $reason = null): void
    {
        StockMovement::create([
            'shop_id' => $shopId,
            'item_type' => $itemType,
            'item_id' => $itemId,
            'type' => $type,
            'quantity' => $quantity,
            'unit_cost' => $unitCost,
            'reason' => $reason,
            'document_type' => $transfer->getMorphClass(),
            'document_id' => $transfer->id,
            'user_id' => $actor->id,
        ]);
    }

    protected function logTransfer(User $actor, StockTransfer $transfer, int $shopId, string $description, array $properties = []): void
    {
        activity('transfert')
            ->performedOn($transfer)
            ->causedBy($actor)
            ->withProperties(['number' => $transfer->number] + $properties)
            ->tap(fn ($activity) => $activity->shop_id = $shopId)
            ->log($description);
    }
}
