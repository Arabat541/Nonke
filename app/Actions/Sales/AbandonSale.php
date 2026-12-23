<?php

namespace App\Actions\Sales;

use App\Actions\Credits\Concerns\WritesCredit;
use App\Actions\Sales\Concerns\WritesSaleStock;
use App\Enums\CreditState;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** Abandonne une vente non encaissée : les articles réservés retournent en stock. */
class AbandonSale
{
    use WritesCredit, WritesSaleStock;

    public static function allowed(User $actor, Sale $sale): bool
    {
        return $actor->can('ventes.vendre')
            && ($actor->isPatron() || $actor->shop_id === $sale->shop_id)
            && $sale->status->isOpen();
    }

    public function handle(User $actor, Sale $sale): Sale
    {
        if (! self::allowed($actor, $sale)) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($actor, $sale) {
            $this->lockShop($sale->shop_id);
            $sale = $this->lockSale($sale);

            if (! $sale->status->isOpen()) {
                throw new StockRuleViolation(['sale' => 'Cette vente ne peut plus être abandonnée.']);
            }

            $this->putBack($actor, $sale, 'Vente abandonnée');

            $sale->status = SaleStatus::Abandonnee;
            $sale->abandoned_by = $actor->id;
            $sale->abandoned_at = now();
            $sale->save();

            if ($sale->isCredit()) {
                $this->endCredit($actor, $this->lockPlan($sale->creditPlan), CreditState::Abandonne);
            }

            $this->logSale($actor, $sale, 'Vente abandonnée', ['abandoned_by' => $actor->id]);

            return $sale;
        });
    }
}
