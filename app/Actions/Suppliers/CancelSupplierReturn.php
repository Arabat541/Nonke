<?php

namespace App\Actions\Suppliers;

use App\Actions\Cash\Concerns\LocksShop;
use App\Actions\Suppliers\Concerns\LogsSupplier;
use App\Actions\Suppliers\Concerns\WritesReturnStock;
use App\Enums\DeviceStatus;
use App\Enums\SupplierReturnStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\SupplierReturn;
use App\Models\User;
use App\Support\InventoryGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Annule un retour envoyé par erreur, tant que le fournisseur n'a répondu sur aucune ligne : chaque appareil reprend son
 * statut d'avant, chaque accessoire sa quantité.
 */
class CancelSupplierReturn
{
    use LocksShop, LogsSupplier, WritesReturnStock;

    public static function allowed(User $actor, SupplierReturn $return): bool
    {
        return self::cancellable($return) && self::permits($actor, $return);
    }

    public function handle(User $actor, SupplierReturn $return): SupplierReturn
    {
        if (! self::permits($actor, $return)) {
            throw new AuthorizationException;
        }

        $shops = $this->shopsToLock($return->shop_id, $return->lines()->pluck('purchase_id'));

        return DB::transaction(function () use ($actor, $return, $shops) {
            $this->lockShops(...$shops);
            InventoryGuard::ensureNoOpenInventory($return->shop_id);
            $return = SupplierReturn::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($return->id);
            if (! self::cancellable($return)) {
                throw new StockRuleViolation(['return' => 'Ce retour est déjà annulé, ou le fournisseur a déjà répondu : il ne peut plus être annulé.']);
            }

            $devices = [];
            $accessories = [];
            foreach ($return->lines()->orderBy('id')->with('item')->get() as $line) {
                $this->backInStock($actor, $return, $line, $line->previous_status, 'Retour annulé');
                $item = $line->item->refresh();
                if ($line->isDevice()) {
                    $devices[] = ['imei' => $item->imei, 'status_before' => DeviceStatus::RetourFournisseur->value, 'status_after' => $item->status->value];
                } else {
                    $accessories[] = [
                        'accessory' => $item->accessory->name, 'quantity' => $line->quantity,
                        'stock_before' => $item->quantity - $line->quantity, 'stock_after' => $item->quantity,
                    ];
                }
            }

            $return->update(['status' => SupplierReturnStatus::Annule, 'cancelled_by' => $actor->id, 'cancelled_at' => now()]);

            $this->logSupplier($actor, $return, 'Retour annulé', [
                'supplier' => $return->supplier->name, 'number' => $return->number, 'devices' => $devices, 'accessories' => $accessories,
            ]);

            return $return;
        });
    }

    private static function cancellable(SupplierReturn $return): bool
    {
        return $return->status === SupplierReturnStatus::Envoye && ! $return->lines()->whereNotNull('outcome')->exists();
    }

    /** Même droit que l'envoi : patron seul si un article a été acheté par une autre boutique. */
    private static function permits(User $actor, SupplierReturn $return): bool
    {
        return SendSupplierReturn::allowed($actor, $return->shop_id)
            && ($actor->isPatron() || ! $return->lines()
                ->whereHas('purchase', fn ($q) => $q->withoutGlobalScope('shop')->where('shop_id', '!=', $return->shop_id))->exists());
    }
}
