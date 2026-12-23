<?php

namespace App\Actions\TradeIns;

use App\Actions\Sales\Concerns\WritesSaleStock;
use App\Actions\TradeIns\Concerns\MovesTradedDevice;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Sale;
use App\Models\TradeIn;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Le vendeur change le prix de reprise d'un troc en attente ou refusé (l'évaluation ne change pas). Sous le plafond
 * (ou auteur qui peut valider) le troc devient encaissable, sinon il repart en validation.
 */
class ChangeTradeInPrice
{
    use MovesTradedDevice, WritesSaleStock;

    public static function allowed(User $actor, Sale $sale): bool
    {
        return $actor->can('ventes.vendre')
            && ($actor->isPatron() || $actor->shop_id === $sale->shop_id)
            && in_array($sale->status, [SaleStatus::EnAttente, SaleStatus::Refusee], true)
            && $sale->isTradeIn();
    }

    public function handle(User $actor, Sale $sale, int $finalPrice): Sale
    {
        if (! self::allowed($actor, $sale)) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($actor, $sale, $finalPrice) {
            $this->lockShop($sale->shop_id);
            $sale = $this->lockSale($sale);
            if (! in_array($sale->status, [SaleStatus::EnAttente, SaleStatus::Refusee], true)) {
                throw new StockRuleViolation(['sale' => "Ce troc n'est plus modifiable."]);
            }

            $trade = $sale->tradeIn;
            $this->ensurePrice($actor, $finalPrice, $trade->suggested_price, $sale->total, 'final_price');

            $before = $trade->final_price;
            $cap = TradeIn::capFor($trade->suggested_price);
            $selfValidated = $finalPrice > $cap && $actor->can('remises.valider');

            $trade->final_price = $finalPrice;
            $trade->save();

            $sale->status = $finalPrice <= $cap || $selfValidated ? SaleStatus::AEncaisser : SaleStatus::EnAttente;
            $sale->validated_by = $selfValidated ? $actor->id : null;
            $sale->validated_at = $selfValidated ? now() : null;
            $sale->refused_by = null;
            $sale->refused_at = null;
            $sale->refusal_note = null;
            $sale->save();

            $amounts = ['trade_in_price' => $finalPrice, 'suggested_price' => $trade->suggested_price];
            $this->logSale($actor, $sale, 'Prix de reprise modifié', ['trade_in_before' => $before] + $amounts + ['author_id' => $actor->id]);
            if ($selfValidated) {
                $this->logSale($actor, $sale, 'Prix de reprise validé', $amounts + ['validated_by' => $actor->id]);
            }

            return $sale;
        });
    }
}
