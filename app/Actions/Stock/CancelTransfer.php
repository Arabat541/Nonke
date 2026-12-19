<?php

namespace App\Actions\Stock;

use App\Actions\Stock\Concerns\WritesTransferStock;
use App\Enums\TransferStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\StockTransfer;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Annule un transfert encore en transit : chaque appareil reprend son statut d'avant l'envoi,
 * chaque quantité d'accessoire revient dans le stock d'envoi.
 */
class CancelTransfer
{
    use WritesTransferStock;

    public static function allowed(User $actor, StockTransfer $transfer): bool
    {
        return $transfer->status === TransferStatus::EnTransit
            && ($actor->isPatron() || ($actor->shop_id === $transfer->from_shop_id && $actor->can('transferts.valider')));
    }

    public function handle(User $actor, StockTransfer $transfer, ?string $reason): void
    {
        DB::transaction(function () use ($actor, $transfer, $reason) {
            $transfer = StockTransfer::withoutGlobalScopes()->lockForUpdate()->findOrFail($transfer->id);

            if (! self::allowed($actor, $transfer)) {
                throw new StockRuleViolation(['transfer' => 'Ce transfert ne peut plus être annulé, ou pas par vous.']);
            }

            foreach ($transfer->items as $item) {
                $this->returnToSender($actor, $transfer, $item, $item->quantity_sent);
            }

            $transfer->update([
                'status' => TransferStatus::Annule,
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'cancel_reason' => $reason,
            ]);

            $this->logTransfer($actor, $transfer, $transfer->from_shop_id, 'Transfert annulé', ['reason' => $reason]);
        });
    }
}
