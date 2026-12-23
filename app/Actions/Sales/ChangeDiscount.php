<?php

namespace App\Actions\Sales;

use App\Actions\Sales\Concerns\WritesSaleStock;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Sale;
use App\Models\User;
use App\Support\DiscountSplit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Le vendeur change la remise d'une vente en attente ou refusée (les articles ne changent pas). Sous le plafond
 * (ou auteur qui peut valider) la vente devient encaissable, sinon elle repart en validation.
 */
class ChangeDiscount
{
    use WritesSaleStock;

    public static function allowed(User $actor, Sale $sale): bool
    {
        return $actor->can('ventes.vendre')
            && ($actor->isPatron() || $actor->shop_id === $sale->shop_id)
            && in_array($sale->status, [SaleStatus::EnAttente, SaleStatus::Refusee], true)
            && ! $sale->isTradeIn(); // un troc se négocie sur le prix de reprise (ChangeTradeInPrice)
    }

    public function handle(User $actor, Sale $sale, int $discount): Sale
    {
        if (! self::allowed($actor, $sale)) {
            throw new AuthorizationException;
        }
        if ($discount < 0) {
            throw new StockRuleViolation(['discount' => 'La remise ne peut pas être négative.']);
        }
        if ($discount > 0 && ! $actor->can('remises.accorder')) {
            throw new StockRuleViolation(['discount' => "Vous n'avez pas le droit d'accorder une remise."]);
        }

        return DB::transaction(function () use ($actor, $sale, $discount) {
            $this->lockShop($sale->shop_id);
            $sale = $this->lockSale($sale);

            if (! in_array($sale->status, [SaleStatus::EnAttente, SaleStatus::Refusee], true)) {
                throw new StockRuleViolation(['sale' => "Cette vente n'est plus modifiable."]);
            }
            if ($discount > $sale->subtotal) {
                throw new StockRuleViolation(['discount' => 'La remise ne peut pas dépasser le total de la vente.']);
            }

            $before = $sale->discount;
            $cap = Sale::capFor($sale->subtotal);
            $selfValidated = $discount > $cap && $actor->can('remises.valider');
            $collectable = $discount <= $cap || $selfValidated;

            $items = $sale->items()->get();
            $lineTotals = $items->map(fn ($i) => $i->unit_price * $i->quantity)->all();
            $shares = DiscountSplit::split($lineTotals, $discount);
            foreach ($items as $key => $item) {
                $item->discount_share = $shares[$key];
                $item->line_total = $lineTotals[$key] - $shares[$key];
                $item->save();
            }

            $sale->discount = $discount;
            $sale->total = $sale->subtotal - $discount;
            $sale->discount_by = $discount > 0 ? $actor->id : null;
            $sale->status = $collectable ? SaleStatus::AEncaisser : SaleStatus::EnAttente;
            $sale->validated_by = $selfValidated ? $actor->id : null;
            $sale->validated_at = $selfValidated ? now() : null;
            $sale->refused_by = null;
            $sale->refused_at = null;
            $sale->refusal_note = null;
            $sale->save();

            $this->logSale($actor, $sale, 'Remise modifiée', [
                'before' => $before,
                'after' => $discount,
                'author_id' => $actor->id,
            ]);
            if ($selfValidated) {
                $this->logSale($actor, $sale, 'Remise validée', ['amount' => $discount, 'validated_by' => $actor->id]);
            }

            return $sale;
        });
    }
}
