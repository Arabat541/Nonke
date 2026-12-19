<?php

namespace App\Actions\Stock;

use App\Actions\Stock\Concerns\WritesTransferStock;
use App\Enums\MovementType;
use App\Enums\TransferStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Device;
use App\Models\Product;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\User;
use App\Support\Imei;
use App\Support\InventoryGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * La boutique de destination confirme la réception article par article. Un appareil reçu change de boutique
 * en gardant son prix de vente et son prix de revient ; un accessoire reçu rejoint la ligne de la destination
 * (coût moyen pondéré). Tout écart (manquant, en trop, IMEI inattendu) laisse le transfert « à régler ».
 */
class ReceiveTransfer
{
    use WritesTransferStock;

    public static function allowed(User $actor, StockTransfer $transfer): bool
    {
        return $transfer->status === TransferStatus::EnTransit
            && ($actor->isPatron() || ($actor->shop_id === $transfer->to_shop_id && $actor->can('transferts.valider')));
    }

    /**
     * @param  array{missing_item_ids?: list<int>, received?: array<int, int>, extra_imeis?: list<string>}  $data
     *                                                                                                             received : quantité reçue par ligne d'accessoire (absente = quantité envoyée).
     */
    public function handle(User $actor, StockTransfer $transfer, array $data): StockTransfer
    {
        if (! $actor->isPatron() && ($actor->shop_id !== $transfer->to_shop_id || ! $actor->can('transferts.valider'))) {
            throw new AuthorizationException;
        }

        InventoryGuard::ensureNoOpenInventory($transfer->to_shop_id);

        $missing = array_map('intval', $data['missing_item_ids'] ?? []);
        $received = $data['received'] ?? [];
        $extras = $this->extraImeis($data['extra_imeis'] ?? []);

        return DB::transaction(function () use ($actor, $transfer, $missing, $received, $extras) {
            $transfer = StockTransfer::withoutGlobalScopes()->lockForUpdate()->findOrFail($transfer->id);

            if ($transfer->status !== TransferStatus::EnTransit) {
                throw new StockRuleViolation(['transfer' => 'Ce transfert a déjà été reçu ou annulé.']);
            }

            $discrepancy = $extras !== [];

            foreach ($transfer->items()->lockForUpdate()->get() as $item) {
                $quantity = $item->isDevice()
                    ? (in_array($item->id, $missing, true) ? 0 : 1)
                    : max(0, (int) ($received[$item->id] ?? $item->quantity_sent));

                $item->update(['quantity_received' => $quantity]);
                $discrepancy = $discrepancy || $quantity !== $item->quantity_sent;

                if ($quantity > 0) {
                    $item->isDevice()
                        ? $this->receiveDevice($actor, $transfer, $item)
                        : $this->receiveProduct($actor, $transfer, $item, $quantity);
                }
            }

            foreach ($extras as $imei) {
                $transfer->extras()->create(['imei' => $imei]);
            }

            $transfer->update([
                'status' => $discrepancy ? TransferStatus::ARegler : TransferStatus::Recu,
                'received_by' => $actor->id,
                'received_at' => now(),
            ]);

            $this->logTransfer($actor, $transfer, $transfer->to_shop_id,
                $discrepancy ? 'Transfert reçu avec écart' : 'Transfert reçu');

            return $transfer;
        });
    }

    /** @return list<string> */
    private function extraImeis(array $imeis): array
    {
        $clean = [];
        foreach (array_values($imeis) as $index => $raw) {
            $imei = Imei::normalize((string) $raw);
            if ($imei === '') {
                continue;
            }
            if (! Imei::isWellFormed($imei)) {
                throw new StockRuleViolation(["extra_imeis.$index" => "L'IMEI doit compter 15 chiffres."]);
            }
            $clean[$imei] = $imei;
        }

        return array_values($clean);
    }

    private function receiveDevice(User $actor, StockTransfer $transfer, StockTransferItem $item): void
    {
        $device = Device::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($item->item_id);
        $device->moveToShop($transfer->to_shop_id);
        $device->status = $item->previous_status;
        $device->save();

        $this->transferMovement($actor, $transfer, $transfer->to_shop_id, $item->item_type, $device->id,
            MovementType::TransfertEntree, 1, $item->unit_cost);
    }

    private function receiveProduct(User $actor, StockTransfer $transfer, StockTransferItem $item, int $quantity): void
    {
        $sent = Product::withoutGlobalScope('shop')->findOrFail($item->item_id);

        $product = Product::withoutGlobalScope('shop')
            ->where('shop_id', $transfer->to_shop_id)->where('accessory_id', $sent->accessory_id)
            ->lockForUpdate()->first()
            ?? Product::create(['shop_id' => $transfer->to_shop_id, 'accessory_id' => $sent->accessory_id]);

        // Coût moyen pondéré avec le coût de l'envoi, arrondi au franc.
        $total = $product->quantity + $quantity;
        $product->average_cost = (int) round(($product->quantity * $product->average_cost + $quantity * $item->unit_cost) / $total);
        $product->quantity = $total;
        // Une ligne sans prix reprend celui de la boutique d'envoi.
        $product->sale_price ??= $sent->sale_price;
        $product->save();

        $this->transferMovement($actor, $transfer, $transfer->to_shop_id, $product->getMorphClass(), $product->id,
            MovementType::TransfertEntree, $quantity, $item->unit_cost);
    }
}
