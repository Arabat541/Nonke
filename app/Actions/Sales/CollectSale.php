<?php

namespace App\Actions\Sales;

use App\Actions\Sales\Concerns\WritesSaleStock;
use App\Actions\TradeIns\Concerns\MovesTradedDevice;
use App\Enums\DeviceStatus;
use App\Enums\PaymentKind;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Device;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** Encaisse une vente validée : paiements, numéro, appareils réservés -> vendus. Le stock est déjà sorti ; l'ancien téléphone d'un troc entre ici. */
class CollectSale
{
    use MovesTradedDevice, WritesSaleStock;

    public static function allowed(User $actor, Sale $sale): bool
    {
        return $actor->can('ventes.vendre')
            && ($actor->isPatron() || $actor->shop_id === $sale->shop_id)
            && $sale->status === SaleStatus::AEncaisser
            && ! $sale->isCredit(); // un crédit se signe (SignCredit)
    }

    /** @param  list<array<string, mixed>>  $payments */
    public function handle(User $actor, Sale $sale, array $payments): Sale
    {
        // Double appui : la vente est déjà encaissée, on la renvoie sans rien écrire.
        if ($sale->status === SaleStatus::Payee) {
            return $sale;
        }
        if (! self::allowed($actor, $sale)) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($actor, $sale, $payments) {
            $this->lockShop($sale->shop_id);
            $sale = $this->lockSale($sale);

            if ($sale->status === SaleStatus::Payee) {
                return $sale;
            }
            if ($sale->status !== SaleStatus::AEncaisser) {
                throw new StockRuleViolation(['sale' => "Cette vente n'est pas prête à être encaissée."]);
            }

            $parts = $this->checkPayments($sale->amountDue(), $payments);

            foreach ($sale->items()->get() as $item) {
                if ($item->isDevice()) {
                    $device = Device::withoutGlobalScope('shop')->lockForUpdate()->findOrFail($item->item_id);
                    if ($device->status !== DeviceStatus::Reserve) {
                        throw new StockRuleViolation(['sale' => "L'appareil {$device->imei} n'est plus réservé pour cette vente."]);
                    }
                    $device->status = DeviceStatus::Vendu;
                    $device->save();
                }
            }

            if ($sale->isTradeIn()) {
                $this->enterTraded($actor, $sale, 'sale');
            }

            $sale->status = SaleStatus::Payee;
            $sale->paid_at = now();
            $sale->save();
            $this->assignNumber($sale);
            $this->writePayments($actor, $sale, $parts, PaymentKind::Encaissement);

            return $sale;
        });
    }
}
