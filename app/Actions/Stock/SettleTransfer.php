<?php

namespace App\Actions\Stock;

use App\Actions\Stock\Concerns\WritesTransferStock;
use App\Enums\DeviceStatus;
use App\Enums\MovementType;
use App\Enums\TransferStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Device;
use App\Models\Product;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\User;
use App\Support\InventoryGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Le patron clôture un transfert « à régler », avec une note : pour chaque ligne en écart, il choisit ce que
 * deviennent les articles manquants (perdus ou rendus à l'envoi) ou en trop (retirés du stock d'envoi ou gardés).
 */
class SettleTransfer
{
    use WritesTransferStock;

    /** Choix permis : manquant (appareil ou accessoire) et accessoire en trop. */
    public const MISSING = ['perdu', 'retour'];

    public const EXTRA = ['retire_envoi', 'garde'];

    public static function allowed(User $actor, StockTransfer $transfer): bool
    {
        return $actor->isPatron() && $transfer->status === TransferStatus::ARegler;
    }

    /**
     * @param  array<int, string>  $resolutions  choix par id de ligne en écart
     */
    public function handle(User $actor, StockTransfer $transfer, array $resolutions, string $note): void
    {
        if (! $actor->isPatron()) {
            throw new AuthorizationException;
        }

        $note = trim($note);
        if ($note === '') {
            throw new StockRuleViolation(['note' => 'Écrivez une note pour expliquer le règlement.']);
        }

        // Un retour ou un retrait change le stock : jamais pendant un inventaire de l'une des deux boutiques.
        InventoryGuard::ensureNoOpenInventory($transfer->from_shop_id, $transfer->to_shop_id);

        DB::transaction(function () use ($actor, $transfer, $resolutions, $note) {
            $transfer = StockTransfer::withoutGlobalScopes()->lockForUpdate()->findOrFail($transfer->id);

            if ($transfer->status !== TransferStatus::ARegler) {
                throw new StockRuleViolation(['transfer' => "Ce transfert n'a pas d'écart à régler."]);
            }

            foreach ($transfer->items()->lockForUpdate()->get() as $item) {
                $difference = $item->difference();
                if (! $difference) {
                    continue;
                }

                $choice = $resolutions[$item->id] ?? null;
                $allowed = $difference < 0 ? self::MISSING : self::EXTRA;
                if (! in_array($choice, $allowed, true)) {
                    throw new StockRuleViolation(["resolutions.{$item->id}" => 'Choisissez ce que devient cet écart.']);
                }

                $this->apply($actor, $transfer, $item, $choice, abs($difference), $note);
                $item->update(['resolution' => $choice]);
            }

            $transfer->update([
                'status' => TransferStatus::Regle,
                'settled_by' => $actor->id,
                'settled_at' => now(),
                'settlement_note' => $note,
            ]);

            $this->logTransfer($actor, $transfer, $transfer->from_shop_id, 'Transfert réglé', ['note' => $note]);
        });
    }

    private function apply(User $actor, StockTransfer $transfer, StockTransferItem $item, string $choice, int $quantity, string $note): void
    {
        match ($choice) {
            'retour' => $this->returnToSender($actor, $transfer, $item, $quantity),
            'perdu' => $this->lose($actor, $transfer, $item, $quantity, $note),
            'retire_envoi' => $this->removeFromSender($actor, $transfer, $item, $quantity, $note),
            'garde' => null,
        };
    }

    /** La quantité est déjà sortie à l'envoi : la perte écrit un mouvement de quantité 0, pour la trace. */
    private function lose(User $actor, StockTransfer $transfer, StockTransferItem $item, int $quantity, string $note): void
    {
        if ($item->isDevice()) {
            $device = Device::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($item->item_id);
            $device->status = DeviceStatus::Perdu;
            $device->save();
            $reason = $note;
        } else {
            $reason = $quantity.' pièce'.($quantity > 1 ? 's' : '').' perdue'.($quantity > 1 ? 's' : '').' : '.$note;
        }

        $this->transferMovement($actor, $transfer, $transfer->from_shop_id, $item->item_type, $item->item_id,
            MovementType::Perte, 0, $item->unit_cost, mb_substr($reason, 0, 255));
    }

    private function removeFromSender(User $actor, StockTransfer $transfer, StockTransferItem $item, int $quantity, string $note): void
    {
        $product = Product::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($item->item_id);
        if ($product->quantity < $quantity) {
            throw new StockRuleViolation(["resolutions.{$item->id}" => "La boutique d'envoi n'en a plus que {$product->quantity} : impossible d'en retirer {$quantity}."]);
        }

        $product->quantity -= $quantity;
        $product->save();

        $this->transferMovement($actor, $transfer, $transfer->from_shop_id, $item->item_type, $item->item_id,
            MovementType::Ajustement, -$quantity, $product->average_cost, mb_substr('Envoyés en trop : '.$note, 0, 255));
    }
}
