<?php

namespace App\Actions\Credits;

use App\Actions\Credits\Concerns\WritesCredit;
use App\Actions\Sales\Concerns\WritesSaleStock;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\CreditPlan;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** Le patron, et lui seul, accorde ou refuse un crédit à un client qui a une échéance en retard dans une boutique. */
class ReviewLateCustomer
{
    use WritesCredit, WritesSaleStock;

    public static function allowed(User $actor, CreditPlan $plan): bool
    {
        return $actor->isPatron() && $plan->awaitsPatron();
    }

    public function handle(User $actor, CreditPlan $plan, bool $accept, ?string $note = null): CreditPlan
    {
        if (! $actor->isPatron()) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($actor, $plan, $accept, $note) {
            $this->lockShop($plan->shop_id);
            $sale = $this->lockSale($plan->sale);
            $plan = $this->lockPlan($plan)->setRelation('sale', $sale);
            if (! $plan->awaitsPatron()) {
                throw new StockRuleViolation(['credit' => "Ce crédit n'attend plus votre accord."]);
            }

            $note = trim((string) $note) ?: null;
            if ($accept) {
                $plan->patron_approved_by = $actor->id;
                $plan->patron_approved_at = now();
                $this->advance($sale, $plan);
            } else {
                $sale->status = SaleStatus::Refusee;
                $sale->refused_by = $actor->id;
                $sale->refused_at = now();
                $sale->refusal_note = $note;
                $sale->save();
            }
            $this->logCredit($actor, $plan, $accept ? 'Crédit accordé à un client en retard' : 'Crédit refusé à un client en retard', ['note' => $note]);

            return $plan;
        });
    }
}
