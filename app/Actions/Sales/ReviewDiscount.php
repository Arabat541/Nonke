<?php

namespace App\Actions\Sales;

use App\Actions\Sales\Concerns\WritesSaleStock;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** Le gérant de la boutique (ou le patron) accepte ou refuse la remise d'une vente en attente. Le stock ne bouge pas. */
class ReviewDiscount
{
    use WritesSaleStock;

    public static function allowed(User $actor, Sale $sale): bool
    {
        return $actor->can('remises.valider')
            && ($actor->isPatron() || $actor->shop_id === $sale->shop_id)
            && $sale->status === SaleStatus::EnAttente;
    }

    public function handle(User $actor, Sale $sale, bool $accept, ?string $note = null): Sale
    {
        if (! self::allowed($actor, $sale)) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($actor, $sale, $accept, $note) {
            $this->lockShop($sale->shop_id);
            $sale = $this->lockSale($sale);

            if ($sale->status !== SaleStatus::EnAttente) {
                throw new StockRuleViolation(['sale' => "Cette vente n'est plus en attente de validation."]);
            }

            $note = $note !== null && trim($note) !== '' ? trim($note) : null;

            if ($accept) {
                $sale->status = SaleStatus::AEncaisser;
                $sale->validated_by = $actor->id;
                $sale->validated_at = now();
                $sale->save();
                $this->logSale($actor, $sale, 'Remise validée', ['amount' => $sale->discount, 'validated_by' => $actor->id]);
            } else {
                $sale->status = SaleStatus::Refusee;
                $sale->refused_by = $actor->id;
                $sale->refused_at = now();
                $sale->refusal_note = $note;
                $sale->save();
                $this->logSale($actor, $sale, 'Remise refusée', ['amount' => $sale->discount, 'refused_by' => $actor->id, 'note' => $note]);
            }

            return $sale;
        });
    }
}
